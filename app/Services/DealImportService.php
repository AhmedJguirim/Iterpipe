<?php

namespace App\Services;

use App\Enums\DealStatus;
use App\Enums\ImportMode;
use App\Exceptions\DealNoLongerExists;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\LostReason;
use App\Models\Organization;
use App\Models\PipelineStage;
use App\Services\Companies\CompanyMatcher;
use App\Services\Deals\DealCompany;
use App\Services\Deals\DealStageMover;
use App\Services\Deals\DefaultPipeline;
use App\Services\Imports\ImportCellParser;
use App\Services\Owners\ImportOwnerResolver;
use App\Services\Owners\OwnerChangeRecorder;
use App\Services\Tasks\StageTasks;
use App\Support\CsvDialect;
use App\Support\MergedRecordText;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reads the rows of a deals import file and creates or updates the deals, as the mode says. In "create only" a row whose
 * id names an existing deal fails; the update modes find the deal by id (deals are never matched by title).
 *
 * Deals are written through Eloquent, so the stage history and the segments follow as from the form. The stage decides
 * the status and its dates (`DealStageMover::attributesFor()`); a created won or lost deal takes its date from the
 * `won at` or `lost at` column, an updated deal never reads them. A created deal also takes its creation date from the
 * `created at` column; an updated deal keeps its own. The import never creates a stage, a contact, a
 * company or a lost reason, and the `currency` column is checked, never stored. A contact or company that is not found
 * is left out and the row is imported with a warning.
 */
class DealImportService
{
    /** The columns of a deals file, in the order the export writes them (the id column apart). */
    public const COLUMNS = [
        'title',
        'value',
        'currency',
        'stage',
        'status',
        'expected close date',
        'lost reason',
        'lost reason note',
        'owner',
        'contact id',
        'contact',
        'contact email',
        'company id',
        'company',
        'company website',
        'notes',
    ];

    /** The record id column of an exported file; read by the modes that update. */
    public const ID_COLUMN = ContactImportService::ID_COLUMN;

    /** The columns the failed rows file adds in front of the original ones, so a corrected file can be imported again. */
    public const FAILED_ROWS_META_COLUMNS = ContactImportService::FAILED_ROWS_META_COLUMNS;

    /**
     * The timestamp columns of an exported file, in the headers the export writes (it names the timezone in the header).
     * `won at`, `lost at` and `created at` are read for a created deal; `updated at` is known and never read.
     */
    private const EXPORT_ONLY_HEADER = '/^(won|lost|created|updated) at( \(.*\))?\z/u';

    private const EXPORT_ONLY_COLUMNS = ['updated at'];

    private const FILE_DATE_HEADER = '/^(won|lost|created) at \((.*)\)\z/iu';

    private const EARLIEST_FILE_DATE = '1970-01-01 00:00:00';

    private const NOT_CLEARABLE_COLUMNS = ['title', 'stage', 'status', 'currency'];

    private const TITLE_MAX_LENGTH = 255;

    private const NOTE_MAX_LENGTH = 1000;

    private const NOTES_MAX_LENGTH = 65535;

    private const CELL_MAX_LENGTH = 255;

    private const MAX_ID_DIGITS = 18;

    private readonly ImportCellParser $parser;

    private readonly string $currency;

    private readonly ImportOwnerResolver $owners;

    private readonly CompanyMatcher $companies;

    private readonly string $organizationTimezone;

    private int $updatedDealsCount = 0;

    /** @var array<string, string> The timezone each of `won at`, `lost at` and `created at` was headed with: an identifier, or the raw text when it is unknown. */
    private array $columnTimezones = [];

    /** The won or lost date the row being imported took from its file, null when it takes none. */
    private ?CarbonImmutable $rowClosedAt = null;

    /** The creation date the row being imported took from its file, null when it takes none. */
    private ?CarbonImmutable $rowCreatedAt = null;

    /** @var array<int, string> What the row being imported left out, one sentence per skipped link. */
    private array $rowWarnings = [];

    /** @var Collection<int, PipelineStage>|null The stages of the default pipeline, in pipeline order. */
    private ?Collection $stages = null;

    /**
     * @param  CsvDialect|null  $dialect  How the file is written (see `ImportCellParser`).
     */
    public function __construct(
        private readonly int $organizationId,
        private readonly int $importerId,
        ?CsvDialect $dialect = null,
        private readonly ImportMode $mode = ImportMode::CreateOnly,
    ) {
        $this->parser = new ImportCellParser($dialect);
        $organization = Organization::findOrFail($organizationId);
        $this->currency = $organization->currencyCode();
        $this->organizationTimezone = Organization::validTimezoneOrUtc($organization->timezone);
        $this->owners = new ImportOwnerResolver($organizationId, $importerId);
        $this->companies = CompanyMatcher::forOrganization($organizationId);
    }

    /**
     * How many existing deals the rows processed so far updated (a row that changes nothing counts too).
     */
    public function updatedDealsCount(): int
    {
        return $this->updatedDealsCount;
    }

    /**
     * The canonical column of each header, in the same order: a column of `COLUMNS` (lowercase), `won at`, `lost at`,
     * `created at` or `updated at` for the export's timestamp headers, found ignoring case and surrounding spaces. Other
     * headers stay as they are. The timezone named by a `won at` or `lost at` header is remembered for the rows.
     *
     * @param  array<int, string>  $headers
     * @return array<int, string>
     */
    public function canonicalHeaders(array $headers): array
    {
        $this->columnTimezones = [];

        foreach ($headers as $header) {
            if (preg_match(self::FILE_DATE_HEADER, trim($header), $matches) === 1) {
                $this->columnTimezones[mb_strtolower($matches[1]).' at'] = $this->timezoneIdentifier($matches[2]) ?? $matches[2];
            }
        }

        return array_map(fn (string $header): string => $this->canonicalColumn($header) ?? $header, $headers);
    }

    /**
     * The first column that two headers of the file map to ("title" and "Title "), or null. The columns of the failed
     * rows file and the `updated at` of an export are never a duplicate (nothing reads it).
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
     * The headers of a file that no column uses, as the notification names them. Deals have no custom fields.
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
     * Process a single row: the cells that can't be cleared, the currency, then the deal the mode and the id give, then
     * every value of the row. Nothing is written unless the whole row is valid.
     *
     * @param  array<string, string>  $row  Keyed by canonical column.
     * @return array{success: bool, error: ?string, warning: ?string}
     */
    public function processRow(array $row): array
    {
        $error = $this->importRow($row);

        return [
            'success' => $error === null,
            'error' => $error,
            'warning' => $error === null && $this->rowWarnings !== [] ? implode(' ', $this->rowWarnings) : null,
        ];
    }

    /**
     * @param  array<string, string>  $row
     */
    private function importRow(array $row): ?string
    {
        $this->rowWarnings = [];
        $this->rowClosedAt = null;
        $this->rowCreatedAt = null;

        foreach (self::NOT_CLEARABLE_COLUMNS as $column) {
            if ($this->cell($row, $column) === '-') {
                return "The '{$column}' column can't be cleared.";
            }
        }

        $currencyError = $this->currencyError($this->cell($row, 'currency'));

        if ($currencyError !== null) {
            return $currencyError;
        }

        $deal = $this->dealOf($row);

        if (is_string($deal)) {
            return $deal;
        }

        $values = $this->valuesOf($row, $deal);

        if (is_string($values)) {
            return $values;
        }

        if ($deal === null) {
            app(StageTasks::class)->withoutCreating(fn () => DB::transaction(function () use ($values): void {
                $created = new Deal([
                    ...$values,
                    'organization_id' => $this->organizationId,
                    'created_by' => $this->importerId,
                ]);

                if ($this->rowCreatedAt !== null) {
                    $created->created_at = $this->rowCreatedAt;
                }

                $created->save();

                $historyDate = $this->rowClosedAt ?? ($this->rowCreatedAt !== null && $created->status !== DealStatus::Open ? ($created->won_at ?? $created->lost_at) : null);

                if ($historyDate !== null) {
                    DealStageMover::backdateCreation($created, $historyDate);
                }
            }));

            return null;
        }

        try {
            app(StageTasks::class)->withoutCreating(
                fn (): bool => app(OwnerChangeRecorder::class)->actingAs($this->importerId, fn (): bool => DB::transaction(fn (): bool => $deal->fill($values)->save())),
            );
        } catch (DealNoLongerExists) {
            return "No deal with id {$this->cell($row, self::ID_COLUMN)}.";
        }

        $this->updatedDealsCount++;

        return null;
    }

    private function currencyError(string $currency): ?string
    {
        if ($currency === '' || strcasecmp($currency, $this->currency) === 0) {
            return null;
        }

        if (preg_match('/^[A-Za-z]{3}$/', $currency) !== 1) {
            return "Invalid value for field 'currency': ".Str::limit($currency, 50);
        }

        $other = strtoupper($currency);

        return "This value is in {$other}, but deals are in {$this->currency}. Convert the value, then write {$this->currency} or leave the currency blank.";
    }

    /**
     * The deal the row updates, null when the row creates a new one, or the error of the row.
     *
     * @param  array<string, string>  $row
     */
    private function dealOf(array $row): Deal|string|null
    {
        $id = $this->cell($row, self::ID_COLUMN);

        if (! $this->mode->updatesExisting()) {
            if ($this->isDigits($id) && Deal::query()->forOrganization($this->organizationId)->whereKey((int) $id)->exists()) {
                return "A deal with id {$id} already exists.";
            }

            return null;
        }

        if ($id === '') {
            return $this->mode->createsNew() ? null : 'An id is required to update a deal.';
        }

        if (! $this->isDigits($id)) {
            return "Invalid value for field 'id': ".Str::limit($id, 50);
        }

        return Deal::query()->forOrganization($this->organizationId)->whereKey((int) $id)->first() ?? "No deal with id {$id}.";
    }

    /**
     * Every value the row gives for the deal, a blank cell keeping the stored one, or the error of the row.
     *
     * @param  array<string, string>  $row
     * @return array<string, mixed>|string
     */
    private function valuesOf(array $row, ?Deal $deal): array|string
    {
        $values = $this->fieldValues($row, $deal);

        if (is_string($values)) {
            return $values;
        }

        $stage = $this->stageValues($row, $deal);

        if (is_string($stage)) {
            return $stage;
        }

        $status = $stage['status'] ?? $deal?->status;

        if ($deal === null) {
            $createdAt = $this->createdAtValue($row);

            if ($createdAt !== null) {
                return $createdAt;
            }
        }

        $closedDate = $deal === null ? $this->closedDateValues($row, $status) : [];

        if (is_string($closedDate)) {
            return $closedDate;
        }

        $lostReason = $this->lostReasonValues($row, $deal, $status);

        if (is_string($lostReason)) {
            return $lostReason;
        }

        $owner = $deal === null ? $this->owners->forNewRecord($row) : $this->owners->forExistingRecord($deal, $row);

        if ($owner['error'] !== null) {
            return $owner['error'];
        }

        $contact = $this->contactValues($row, $deal);

        if (is_string($contact)) {
            return $contact;
        }

        $company = $this->companyValues($row, $deal, $contact['contact_id'] ?? null);

        if (is_string($company)) {
            return $company;
        }

        return [
            ...$values,
            ...$stage,
            ...$closedDate,
            ...$lostReason,
            ...($deal === null ? ['owner_id' => $owner['owner_id']] : $owner['attributes']),
            ...$contact,
            ...$company,
        ];
    }

    /**
     * The title, value, expected close date and notes of the row.
     *
     * @param  array<string, string>  $row
     * @return array<string, mixed>|string
     */
    private function fieldValues(array $row, ?Deal $deal): array|string
    {
        $values = [];

        $title = $this->cell($row, 'title');

        if ($title === '' && $deal === null) {
            return 'Title is required.';
        }

        if (mb_strlen($title) > self::TITLE_MAX_LENGTH) {
            return "The title can't be longer than ".self::TITLE_MAX_LENGTH.' characters.';
        }

        if ($title !== '') {
            $values['title'] = $title;
        }

        $value = $this->cell($row, 'value');

        if ($value === '-') {
            $values['value'] = null;
        } elseif ($value !== '') {
            $parsed = $this->parser->parseMoney($value);

            if ($parsed === null) {
                return "Invalid value for field 'value': ".Str::limit($value, 50);
            }

            $values['value'] = $parsed;
        }

        $date = $this->cell($row, 'expected close date');

        if ($date === '-') {
            $values['expected_close_date'] = null;
        } elseif ($date !== '') {
            $parsed = $this->parser->formatDate($date);

            if ($parsed === null) {
                return "Invalid value for field 'expected close date': ".Str::limit($date, 50);
            }

            $values['expected_close_date'] = $parsed;
        }

        $notes = $this->cell($row, 'notes');

        if ($notes === '-') {
            $values['notes'] = null;
        } elseif ($notes !== '') {
            if (mb_strlen($notes) > self::NOTES_MAX_LENGTH) {
                return "The notes can't be longer than ".self::NOTES_MAX_LENGTH.' characters.';
            }

            $values['notes'] = $notes;
        }

        return $values;
    }

    /**
     * The stage of the row and what it decides: the status of the deal and its won and lost dates. A closed status
     * names its stage; an open one needs an open stage; a blank status lets the stage cell decide. Empty when an
     * existing deal keeps its stage.
     *
     * @param  array<string, string>  $row
     * @return array<string, mixed>|string
     */
    private function stageValues(array $row, ?Deal $deal): array|string
    {
        $statusCell = $this->cell($row, 'status');
        $status = null;

        if ($statusCell !== '') {
            $status = $this->parser->enumFromCell(DealStatus::class, $statusCell);

            if (! $status instanceof DealStatus) {
                return "Invalid value for field 'status': ".Str::limit($statusCell, 50);
            }
        }

        $stageCell = $this->cell($row, 'stage');
        $current = $deal === null ? null : $this->stages()->firstWhere('id', $deal->pipeline_stage_id);

        if ($status === DealStatus::Won || $status === DealStatus::Lost) {
            $stage = $this->firstStageOfType($status);
        } elseif ($stageCell !== '') {
            $stage = $this->stages()->first(fn (PipelineStage $candidate): bool => $this->nameKey($candidate->name) === $this->nameKey($stageCell));

            if ($stage === null) {
                return "No stage named '".Str::limit($stageCell, 50)."' in the pipeline.";
            }

            if ($status === DealStatus::Open && $stage->type !== DealStatus::Open) {
                return "The stage '{$stage->name}' is not an open stage, but the status is Open.";
            }
        } elseif ($deal === null) {
            $stage = $this->firstStageOfType(DealStatus::Open);
        } elseif ($status === DealStatus::Open) {
            $stage = $current?->type === DealStatus::Open ? $current : $this->firstStageOfType(DealStatus::Open);
        } else {
            return [];
        }

        return DealStageMover::attributesFor($stage, $deal);
    }

    /**
     * The creation date a created deal takes from its `created at` column (a blank cell or "-" leaves today): the
     * error of the row, or null. Remembers the date in `$rowCreatedAt`. An updated deal never gets here.
     *
     * @param  array<string, string>  $row
     */
    private function createdAtValue(array $row): ?string
    {
        $cell = $this->cell($row, 'created at');

        if ($cell === '' || $cell === '-') {
            return null;
        }

        $timezone = $this->columnTimezones['created at'] ?? $this->organizationTimezone;

        if ($this->timezoneIdentifier($timezone) === null) {
            return "The timezone '".Str::limit($timezone, 50)."' in the 'created at' header is not known.";
        }

        $date = $this->parser->parseDateTime($cell, $timezone);

        if ($date === null) {
            return "Invalid value for field 'created at': ".Str::limit($cell, 50);
        }

        if ($date->greaterThan(now())) {
            return "The creation date can't be in the future.";
        }

        if ($date->lessThan(CarbonImmutable::parse(self::EARLIEST_FILE_DATE, 'UTC'))) {
            return "The creation date can't be before 01-01-1970.";
        }

        $this->rowCreatedAt = $date;

        return null;
    }

    /**
     * The won or lost date a created deal takes from its file, as `won_at` or `lost_at` in UTC (empty when the cell is
     * blank or "-", which leaves today), or the error of the row. Remembers it in `$rowClosedAt` for the history row.
     * An updated deal never gets here.
     *
     * @param  array<string, string>  $row
     * @return array<string, CarbonImmutable>|string
     */
    private function closedDateValues(array $row, ?DealStatus $status): array|string
    {
        $values = [];

        foreach (['won' => DealStatus::Won, 'lost' => DealStatus::Lost] as $word => $required) {
            $column = "{$word} at";
            $cell = $this->cell($row, $column);

            if ($cell === '' || $cell === '-') {
                continue;
            }

            if ($status !== $required) {
                return "A {$word} date can only be given to a {$word} deal.";
            }

            $timezone = $this->columnTimezones[$column] ?? $this->organizationTimezone;

            if ($this->timezoneIdentifier($timezone) === null) {
                return "The timezone '".Str::limit($timezone, 50)."' in the '{$column}' header is not known.";
            }

            $date = $this->parser->parseDateTime($cell, $timezone);

            if ($date === null) {
                return "Invalid value for field '{$column}': ".Str::limit($cell, 50);
            }

            if ($date->greaterThan(now())) {
                return "The {$word} date can't be in the future.";
            }

            if ($date->lessThan(CarbonImmutable::parse(self::EARLIEST_FILE_DATE, 'UTC'))) {
                return "The {$word} date can't be before 01-01-1970.";
            }

            if ($this->rowCreatedAt !== null && $date->lessThan($this->rowCreatedAt)) {
                return "The {$word} date can't be before the creation date.";
            }

            $values["{$word}_at"] = $date;
            $this->rowClosedAt = $date;
        }

        return $values;
    }

    /**
     * The identifier of a timezone named in any letter case, or null when there is no such timezone.
     */
    private function timezoneIdentifier(string $name): ?string
    {
        foreach (Organization::timezoneIdentifiers() as $identifier) {
            if (strcasecmp($identifier, $name) === 0) {
                return $identifier;
            }
        }

        return null;
    }

    /**
     * The lost reason and its note, read only for a lost deal.
     *
     * @param  array<string, string>  $row
     * @return array<string, mixed>|string
     */
    private function lostReasonValues(array $row, ?Deal $deal, ?DealStatus $status): array|string
    {
        $reason = $this->cell($row, 'lost reason');
        $note = $this->cell($row, 'lost reason note');

        if ($status !== DealStatus::Lost) {
            $given = ($reason !== '' && $reason !== '-') || ($note !== '' && $note !== '-');

            return $given ? 'A lost reason can only be given to a lost deal.' : [];
        }

        $values = [];

        if ($reason === '-') {
            $values['lost_reason_id'] = null;
        } elseif ($reason !== '') {
            $found = $this->lostReasonNamed($reason, $deal);

            if ($found === null) {
                return "No lost reason named '".Str::limit($reason, 50)."'. Add it on the Lost reasons page first.";
            }

            $values['lost_reason_id'] = $found->getKey();
        }

        if ($note === '-') {
            $values['lost_reason_note'] = null;
        } elseif ($note !== '') {
            if (mb_strlen($note) > self::NOTE_MAX_LENGTH) {
                return "The lost reason note can't be longer than ".self::NOTE_MAX_LENGTH.' characters.';
            }

            $values['lost_reason_note'] = $note;
        }

        return $values;
    }

    /**
     * A live lost reason of the organization by name, or the deal's own current one (it may have been deleted since).
     */
    private function lostReasonNamed(string $name, ?Deal $deal): ?LostReason
    {
        $live = LostReason::query()
            ->forOrganization($this->organizationId)
            ->whereRaw('lower(trim(name)) = ?', [$this->nameKey($name)])
            ->orderBy('id')
            ->first();

        if ($live !== null || $deal?->lost_reason_id === null) {
            return $live;
        }

        $own = LostReason::withTrashed()->forOrganization($this->organizationId)->find($deal->lost_reason_id);

        return $own !== null && $this->nameKey($own->name) === $this->nameKey($name) ? $own : null;
    }

    /**
     * The contact of the row: the first filled cell of `contact id`, `contact email` and `contact` decides, `-` clears,
     * and the deal's own current contact is always accepted.
     *
     * @param  array<string, string>  $row
     * @return array{contact_id?: ?int}|string
     */
    private function contactValues(array $row, ?Deal $deal): array|string
    {
        foreach (['contact id', 'contact email', 'contact'] as $column) {
            $cell = $this->cell($row, $column);

            if ($cell === '') {
                continue;
            }

            if ($cell === '-') {
                return ['contact_id' => null];
            }

            if (mb_strlen($cell) > self::CELL_MAX_LENGTH) {
                return "Invalid value for field '{$column}': ".Str::limit($cell, 50);
            }

            $current = $deal?->contact_id === null ? null : Contact::withTrashed()->forOrganization($this->organizationId)->find($deal->contact_id);

            if ($current !== null && $this->namesContact($current, $column, $cell)) {
                return [];
            }

            $contact = $this->contactByCell($column, $cell);

            if ($contact === null) {
                $this->rowWarnings[] = $this->contactNotFound($column, $cell).' The deal was imported without this contact.';

                return [];
            }

            return is_string($contact) ? $contact : ['contact_id' => (int) $contact->getKey()];
        }

        return [];
    }

    private function contactNotFound(string $column, string $cell): string
    {
        return match ($column) {
            'contact' => "No contact named {$cell}.",
            'contact id' => "No contact with id {$cell}.",
            default => "No contact with email '".mb_strtolower($cell)."'.",
        };
    }

    private function namesContact(Contact $contact, string $column, string $cell): bool
    {
        return match ($column) {
            'contact id' => $this->isDigits($cell) && (int) $cell === (int) $contact->getKey(),
            'contact email' => $contact->email !== null && mb_strtolower($contact->email) === mb_strtolower($cell),
            default => $this->nameKey((string) $contact->name) === $this->nameKey($cell),
        };
    }

    /**
     * The contact a cell names, a message when it can't be linked, or null when none is found.
     */
    private function contactByCell(string $column, string $cell): Contact|string|null
    {
        if ($column === 'contact') {
            $named = Contact::query()
                ->forOrganization($this->organizationId)
                ->whereRaw('lower(trim(name)) = ?', [$this->nameKey($cell)])
                ->orderBy('id')
                ->limit(2)
                ->get();

            return match ($named->count()) {
                0 => null,
                1 => $named->first(),
                default => "Several contacts are named {$cell}. Use the contact id or email to choose.",
            };
        }

        if ($column === 'contact id') {
            if (! $this->isDigits($cell)) {
                return "Invalid value for field 'contact id': ".Str::limit($cell, 50);
            }

            $contact = Contact::withTrashed()->forOrganization($this->organizationId)->whereKey((int) $cell)->first();
            $by = "with id {$cell}";
        } else {
            $contact = Contact::withTrashed()->forOrganization($this->organizationId)->where('email', mb_strtolower($cell))->first();
            $by = "with email '".mb_strtolower($cell)."'";
        }

        if ($contact === null) {
            return null;
        }

        if ($contact->isErased()) {
            return "The contact {$by} was erased and can't be linked to a deal.";
        }

        if ($contact->isMerged()) {
            return "The contact {$by} was merged into ".MergedRecordText::survivor($contact).'. Use that contact instead.';
        }

        if ($contact->trashed()) {
            return "The contact {$by} is in the trash. Restore it first.";
        }

        return $contact;
    }

    /**
     * The company of the row: `company id` decides when filled, else the name with its website. `-` clears, the deal's
     * own current company is always accepted, and a new deal without a company gets its contact's only live company.
     *
     * @param  array<string, string>  $row
     * @return array{company_id?: ?int}|string
     */
    private function companyValues(array $row, ?Deal $deal, ?int $contactId): array|string
    {
        $id = $this->cell($row, 'company id');
        $name = $this->cell($row, 'company');
        $website = $this->cell($row, 'company website');

        if ($id === '' && $name === '' && $website === '') {
            return $deal === null && $contactId !== null
                ? ['company_id' => app(TenantContext::class)->run($this->organizationId, fn (): ?int => DealCompany::defaultIdFor($contactId))]
                : [];
        }

        $decidingColumn = $id !== '' ? 'company id' : ($name !== '' ? 'company' : 'company website');
        $deciding = $this->cell($row, $decidingColumn);

        if ($deciding === '-') {
            return ['company_id' => null];
        }

        foreach ([$decidingColumn, ...($decidingColumn === 'company id' ? [] : ['company website'])] as $column) {
            if (mb_strlen($this->cell($row, $column)) > self::CELL_MAX_LENGTH) {
                return "Invalid value for field '{$column}': ".Str::limit($this->cell($row, $column), 50);
            }
        }

        $current = $deal?->company_id === null ? null : Company::withTrashed()->forOrganization($this->organizationId)->find($deal->company_id);

        if ($current !== null && $this->namesCompany($current, $id, $name, $website)) {
            return [];
        }

        $company = $id !== '' ? $this->companyById($id) : $this->companyByName($name, $website);

        if ($company === null) {
            $this->rowWarnings[] = $this->companyNotFound($id, $name, $website).' The deal was imported without this company.';

            return [];
        }

        return is_string($company) ? $company : ['company_id' => (int) $company->getKey()];
    }

    private function namesCompany(Company $company, string $id, string $name, string $website): bool
    {
        if ($id !== '') {
            return $this->isDigits($id) && (int) $id === (int) $company->getKey();
        }

        if ($name === '' || $this->nameKey((string) $company->name) !== $this->nameKey($name)) {
            return false;
        }

        return $website === '' || Company::domainFrom($website) === $company->domain;
    }

    /**
     * The company an id names, a message when it can't be linked, or null when none is found.
     */
    private function companyById(string $id): Company|string|null
    {
        if (! $this->isDigits($id)) {
            return "Invalid value for field 'company id': ".Str::limit($id, 50);
        }

        $company = Company::withTrashed()->forOrganization($this->organizationId)->whereKey((int) $id)->first();

        if ($company === null) {
            return null;
        }

        if ($company->isMerged()) {
            return "The company with id {$id} was merged into ".MergedRecordText::survivor($company).'. Use that company instead.';
        }

        if ($company->trashed()) {
            return "The company with id {$id} is in the trash. Restore it first.";
        }

        return $company;
    }

    /**
     * The company a name and website name, a message when it can't be linked, or null when none is found.
     */
    private function companyByName(string $name, string $website): Company|string|null
    {
        $match = $this->companies->match($name === '' ? null : $name, $website);

        if ($match->isFailed()) {
            return (string) $match->reason;
        }

        if ($match->company === null) {
            return null;
        }

        return $match->company;
    }

    private function companyNotFound(string $id, string $name, string $website): string
    {
        return match (true) {
            $id !== '' => "No company with id {$id}.",
            $name !== '' => "No company named {$name}.",
            default => "No company with the website {$website}.",
        };
    }

    /**
     * The stages of the organization's default pipeline in pipeline order, loaded once.
     *
     * @return Collection<int, PipelineStage>
     */
    private function stages(): Collection
    {
        return $this->stages ??= DefaultPipeline::stagesOf($this->organizationId);
    }

    private function firstStageOfType(DealStatus $type): PipelineStage
    {
        return $this->stages()->first(fn (PipelineStage $stage): bool => $stage->type === $type)
            ?? DefaultPipeline::stageOfType($this->organizationId, $type);
    }

    private function isDigits(string $cell): bool
    {
        return preg_match('/^\d{1,'.self::MAX_ID_DIGITS.'}\z/', $cell) === 1;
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
        return trim(str_replace("\0", '', (string) ($row[$column] ?? '')));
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
