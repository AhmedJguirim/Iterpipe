<?php

namespace App\Services;

use App\Enums\ImportMode;
use App\Models\CatalogItem;
use App\Models\Organization;
use App\Services\Imports\ImportCellParser;
use App\Support\CsvDialect;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Reads the rows of a catalog items import file and creates or updates the items, as the mode says. In "create only" an
 * existing item is never updated: its row fails. Archived items are never imported or changed, and the import never
 * archives, restores or deletes. The `currency` and `archived` columns of an exported file are checked, never stored.
 */
class CatalogItemImportService
{
    /** The columns of a catalog items file, in the order the export writes them (the id column apart). */
    public const COLUMNS = ['name', 'description', 'unit price', 'tax rate', 'currency', 'archived'];

    /** The record id column of an exported file; read by the update modes of the import. */
    public const ID_COLUMN = ContactImportService::ID_COLUMN;

    /** The columns the failed rows file adds in front of the original ones, so a corrected file can be imported again. */
    public const FAILED_ROWS_META_COLUMNS = ContactImportService::FAILED_ROWS_META_COLUMNS;

    /** The timestamp columns of an exported file: known, and never read. The export names the timezone in the header. */
    private const EXPORT_ONLY_HEADER = '/^(created|updated) at( \(.*\))?$/u';

    private const EXPORT_ONLY_COLUMNS = ['created at', 'updated at'];

    private const NAME_MAX_LENGTH = 100;

    private const DESCRIPTION_MAX_LENGTH = 255;

    private const MAX_ID_DIGITS = 18;

    private readonly ImportCellParser $parser;

    private readonly string $currency;

    private int $updatedItemsCount = 0;

    /** @var array<string, array{id: int, name: string}>|null The live items by lowercase trimmed name. */
    private ?array $liveItems = null;

    /**
     * @param  CsvDialect|null  $dialect  How the file is written (see `ImportCellParser`).
     */
    public function __construct(
        private readonly int $organizationId,
        ?CsvDialect $dialect = null,
        private readonly ImportMode $mode = ImportMode::CreateOnly,
    ) {
        $this->parser = new ImportCellParser($dialect);
        $this->currency = Organization::findOrFail($organizationId)->currencyCode();
    }

    /**
     * How many existing items the rows processed so far updated.
     */
    public function updatedItemsCount(): int
    {
        return $this->updatedItemsCount;
    }

    /**
     * The canonical column of each header, in the same order: a column of `COLUMNS` (lowercase), `created at` /
     * `updated at` for the export's timestamp headers, found ignoring case and surrounding spaces. Other headers stay
     * as they are.
     *
     * @param  array<int, string>  $headers
     * @return array<int, string>
     */
    public function canonicalHeaders(array $headers): array
    {
        return array_map(fn (string $header): string => $this->canonicalColumn($header) ?? $header, $headers);
    }

    /**
     * The first column that two headers of the file map to ("name" and "Name "), or null. The columns of the failed
     * rows file and the timestamps of an export are never a duplicate (nothing reads them): files downloaded before they were written once still carry them twice.
     *
     * @param  array<int, string>  $headers
     */
    public function duplicatedColumn(array $headers): ?string
    {
        $known = array_filter(
            array_map($this->canonicalColumn(...), $headers),
            fn (?string $column): bool => $column !== null && ! in_array($column, [...self::FAILED_ROWS_META_COLUMNS, ...self::EXPORT_ONLY_COLUMNS], true),
        );

        return array_search(true, array_map(fn (int $count): bool => $count > 1, array_count_values($known)), true) ?: null;
    }

    /**
     * The headers of a file that no column uses, as the notification names them. The catalog has no custom fields.
     *
     * @param  array<int, string>  $headers
     * @return array<int, string>
     */
    public function ignoredColumns(array $headers): array
    {
        return array_values(array_map(
            fn (string $header): string => "\"{$header}\"",
            array_unique(array_filter(
                $headers,
                fn (string $header): bool => $header !== '' && $this->canonicalColumn($header) === null,
            )),
        ));
    }

    /**
     * Process a single row: the checks of the `archived`, `currency`, `name` and `unit price` cells first, then the
     * mode: "create only" creates, the update modes match the row to an existing item by id or name.
     *
     * @param  array<string, string>  $row  Keyed by canonical column.
     * @return array{success: bool, error: ?string}
     */
    public function processRow(array $row): array
    {
        $error = $this->checkedCells($row);

        if ($error === null) {
            $error = $this->mode->updatesExisting() ? $this->updateOrCreate($row) : $this->create($row);
        }

        return ['success' => $error === null, 'error' => $error];
    }

    /**
     * @param  array<string, string>  $row
     */
    private function checkedCells(array $row): ?string
    {
        $archived = $this->cell($row, 'archived');

        if ($archived !== '') {
            $isArchived = $this->parser->yesNoFromCell($archived);

            if ($isArchived === null) {
                return "Invalid value for field 'archived': {$archived}";
            }

            if ($isArchived) {
                return 'Archived items are not imported. To use this item again, restore it on the Products & services page.';
            }
        }

        $currencyError = $this->currencyError($this->cell($row, 'currency'));

        if ($currencyError !== null) {
            return $currencyError;
        }

        if ($this->cell($row, 'name') === '-') {
            return "The 'name' column can't be cleared.";
        }

        if ($this->cell($row, 'unit price') === '-') {
            return "The 'unit price' column can't be cleared.";
        }

        return null;
    }

    private function currencyError(string $currency): ?string
    {
        if ($currency === '' || strcasecmp($currency, $this->currency) === 0) {
            return null;
        }

        if (preg_match('/^[A-Za-z]{3}$/', $currency) !== 1) {
            return "Invalid value for field 'currency': {$currency}";
        }

        $other = strtoupper($currency);

        return "This price is in {$other}, but the catalog is in {$this->currency}. Convert the price, then write {$this->currency} or leave the currency blank.";
    }

    /**
     * @param  array<string, string>  $row
     */
    private function create(array $row): ?string
    {
        $name = $this->cell($row, 'name');

        $nameError = $this->newNameError($name);

        if ($nameError !== null) {
            return $nameError;
        }

        $values = $this->values($row, creating: true);

        if (is_string($values)) {
            return $values;
        }

        try {
            $item = DB::transaction(fn (): CatalogItem => CatalogItem::create([...$values, 'name' => $name, 'organization_id' => $this->organizationId]));
        } catch (UniqueConstraintViolationException) {
            return "A catalog item named {$name} already exists.";
        }

        $this->rememberName($item);

        return null;
    }

    /**
     * @param  array<string, string>  $row
     */
    private function updateOrCreate(array $row): ?string
    {
        $id = $this->cell($row, self::ID_COLUMN);

        if ($id !== '') {
            return $this->updateById($id, $row);
        }

        $name = $this->cell($row, 'name');

        if ($name === '') {
            return 'Name is required.';
        }

        $found = $this->liveItems()[$this->nameKey($name)] ?? null;

        if ($found !== null) {
            $item = CatalogItem::forOrganization($this->organizationId)->find($found['id']);

            return $item === null ? $this->createUnlessUpdateOnly($name, $row) : $this->update($item, $row, renames: false);
        }

        return $this->createUnlessUpdateOnly($name, $row);
    }

    /**
     * @param  array<string, string>  $row
     */
    private function createUnlessUpdateOnly(string $name, array $row): ?string
    {
        if ($this->mode === ImportMode::UpdateOnly) {
            return "No catalog item named {$name}.";
        }

        return $this->create($row);
    }

    /**
     * @param  array<string, string>  $row
     */
    private function updateById(string $id, array $row): ?string
    {
        if (preg_match('/^\d{1,'.self::MAX_ID_DIGITS.'}$/', $id) !== 1) {
            return "Invalid value for field 'id': {$id}";
        }

        $item = CatalogItem::withTrashed()->forOrganization($this->organizationId)->whereKey((int) $id)->first();

        if ($item === null) {
            return "No catalog item with id {$id}.";
        }

        if ($item->trashed()) {
            return "The catalog item with id {$id} is archived. Restore it on the Products & services page first.";
        }

        return $this->update($item, $row, renames: true);
    }

    /**
     * @param  array<string, string>  $row
     */
    private function update(CatalogItem $item, array $row, bool $renames): ?string
    {
        $name = $this->cell($row, 'name');
        $renamed = $renames && $name !== '' && $name !== $item->name;

        if ($renamed) {
            $nameError = $this->newNameError($name, $item->getKey());

            if ($nameError !== null) {
                return $nameError;
            }
        }

        $values = $this->values($row, creating: false);

        if (is_string($values)) {
            return $values;
        }

        if ($renamed) {
            $values['name'] = $name;
        }

        $oldName = $item->name;

        try {
            DB::transaction(fn (): bool => $item->fill($values)->save());
        } catch (UniqueConstraintViolationException) {
            return "A catalog item named {$name} already exists.";
        }

        if ($renamed) {
            $this->forgetName($oldName);
            $this->rememberName($item);
        }

        $this->updatedItemsCount++;

        return null;
    }

    /**
     * Why a name cannot be given to a new or renamed item, or null: blank, too long, or already used by another live item.
     */
    private function newNameError(string $name, ?int $exceptId = null): ?string
    {
        if ($name === '') {
            return 'Name is required.';
        }

        if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            return "The name can't be longer than ".self::NAME_MAX_LENGTH.' characters.';
        }

        $existing = $this->liveItems()[$this->nameKey($name)] ?? null;

        if ($existing !== null && $existing['id'] !== $exceptId) {
            return "A catalog item named {$existing['name']} already exists.";
        }

        return null;
    }

    /**
     * The values the row gives: a blank cell keeps the current value, "-" clears the description and the tax rate.
     * A new item needs a unit price.
     *
     * @param  array<string, string>  $row
     * @return array<string, ?string>|string The values to write, or the error of the row.
     */
    private function values(array $row, bool $creating): array|string
    {
        $values = [];

        $unitPrice = $this->cell($row, 'unit price');

        if ($unitPrice === '' && $creating) {
            return 'Unit price is required.';
        }

        if ($unitPrice !== '') {
            $parsed = $this->parser->parseMoney($unitPrice);

            if ($parsed === null) {
                return "Invalid value for field 'unit price': {$unitPrice}";
            }

            $values['unit_price'] = $parsed;
        }

        $taxRate = $this->cell($row, 'tax rate');

        if ($taxRate === '-') {
            $values['tax_rate'] = null;
        } elseif ($taxRate !== '') {
            $parsed = $this->taxRate($taxRate);

            if ($parsed === null) {
                return "Invalid value for field 'tax rate': {$taxRate}";
            }

            $values['tax_rate'] = $parsed;
        } elseif ($creating) {
            $values['tax_rate'] = null;
        }

        $description = $this->cell($row, 'description');

        if ($description === '-') {
            $values['description'] = null;
        } elseif ($description !== '') {
            if (mb_strlen($description) > self::DESCRIPTION_MAX_LENGTH) {
                return "The description can't be longer than ".self::DESCRIPTION_MAX_LENGTH.' characters.';
            }

            $values['description'] = $description;
        } elseif ($creating) {
            $values['description'] = null;
        }

        return $values;
    }

    /**
     * A tax rate from 0 to 100 with at most 2 decimals, as a 2-decimal string, or null.
     */
    private function taxRate(string $trimmed): ?string
    {
        $number = $this->parser->parseNumber($trimmed);

        if ($number === null) {
            return null;
        }

        $rounded = round($number, 2);

        if (abs($number - $rounded) > 0.000001 || $rounded < 0 || $rounded > 100) {
            return null;
        }

        return number_format($rounded, 2, '.', '');
    }

    /**
     * The live items of the organization by name, loaded once and kept current after each create or rename.
     *
     * @return array<string, array{id: int, name: string}>
     */
    private function liveItems(): array
    {
        if ($this->liveItems === null) {
            $this->liveItems = [];

            foreach (CatalogItem::forOrganization($this->organizationId)->orderBy('id')->pluck('name', 'id') as $id => $name) {
                $this->liveItems[$this->nameKey($name)] ??= ['id' => (int) $id, 'name' => $name];
            }
        }

        return $this->liveItems;
    }

    private function forgetName(string $name): void
    {
        $this->liveItems();

        unset($this->liveItems[$this->nameKey($name)]);
    }

    private function rememberName(CatalogItem $item): void
    {
        $this->liveItems();

        $this->liveItems[$this->nameKey($item->name)] = ['id' => (int) $item->getKey(), 'name' => $item->name];
    }

    private function nameKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /**
     * @param  array<string, string>  $row
     */
    private function cell(array $row, string $column): string
    {
        return trim((string) ($row[$column] ?? ''));
    }

    /**
     * The canonical column a header maps to, or null when the import does not know it.
     */
    private function canonicalColumn(string $header): ?string
    {
        $key = mb_strtolower(trim($header));

        if (in_array($key, [...self::COLUMNS, ...self::FAILED_ROWS_META_COLUMNS, self::ID_COLUMN], true)) {
            return $key;
        }

        if (preg_match(self::EXPORT_ONLY_HEADER, $key, $matches) === 1) {
            return "{$matches[1]} at";
        }

        return null;
    }
}
