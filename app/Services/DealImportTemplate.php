<?php

namespace App\Services;

use App\Enums\DealStatus;
use App\Models\Organization;
use App\Services\Deals\DefaultPipeline;
use App\Support\TemporaryFile;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Spatie\SimpleExcel\SimpleExcelWriter;

/**
 * Builds the deals import template: the headers the import expects and one example row that imports unchanged, as an
 * .xlsx file with typed cells (see `CompanyImportTemplate`). The example leaves the contact and company cells blank,
 * so it imports in any organization, and its owner blank, so the deal gets no owner (only a file without an `owner`
 * column makes the importer the owner).
 */
class DealImportTemplate
{
    private const COLUMN_WIDTH = 22;

    /** The empty rows written below the example, only so that their cells carry the column format. */
    private const FORMATTED_EMPTY_ROWS = 1000;

    /** The columns written as numbers (no text format). */
    private const NUMBER_COLUMNS = ['value'];

    /** The columns written as dates. */
    private const DATE_COLUMNS = ['expected close date'];

    public function __construct(private readonly int $organizationId) {}

    public static function forOrganization(int $organizationId): self
    {
        return new self($organizationId);
    }

    /** @return array<int, string> */
    public function headers(): array
    {
        return DealImportService::COLUMNS;
    }

    /** @return array<int, string|int|float|DateTimeInterface> */
    public function exampleRow(): array
    {
        return [
            'Website redesign',
            12500.5,
            Organization::query()->findOrFail($this->organizationId)->currencyCode(),
            DefaultPipeline::stageOfType($this->organizationId, DealStatus::Open)->name,
            'Open',
            DateTimeImmutable::createFromInterface(CarbonImmutable::today()->addMonth())->setTime(0, 0),
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            'Found at the trade fair',
        ];
    }

    /**
     * Writes the template as an .xlsx file to a temporary file.
     *
     * @return string The absolute path of the file.
     */
    public function writeXlsx(): string
    {
        $path = TemporaryFile::reserve('deals-template-', 'xlsx');
        $columnCount = count($this->headers());

        $writer = SimpleExcelWriter::create(
            $path,
            'xlsx',
            fn (Writer $writer) => $writer->getOptions()->setColumnWidth(self::COLUMN_WIDTH, ...range(1, $columnCount)),
        )->noHeaderRow();

        $headerStyle = (new Style)->setFontBold()->setFormat('@');

        $writer->addRow(new Row(array_map(
            fn (string $header): Cell => Cell::fromValue($header, $headerStyle),
            $this->headers(),
        )));
        $writer->addRow(new Row($this->cells($this->exampleRow())));

        $emptyRow = new Row($this->formattedEmptyCells($columnCount));

        for ($i = 0; $i < self::FORMATTED_EMPTY_ROWS; $i++) {
            $writer->addRow($emptyRow);
        }

        $writer->close();

        return $path;
    }

    /**
     * The cells of one formatted empty row. OpenSpout skips a row whose cells are all empty, even when they carry a
     * format, so the first cell holds an empty string; the import reads it as blank and skips the row.
     *
     * @return array<int, Cell>
     */
    private function formattedEmptyCells(int $columnCount): array
    {
        $cells = $this->cells(array_fill(0, $columnCount, null));
        $cells[0] = new StringCell('', $cells[0]->getStyle());

        return $cells;
    }

    /**
     * @param  array<int, string|int|float|DateTimeInterface|null>  $values  One value per column, in the order of the headers.
     * @return array<int, Cell>
     */
    private function cells(array $values): array
    {
        $styles = $this->columnStyles();

        return array_map(
            fn (string|int|float|DateTimeInterface|null $value, int $index): Cell => Cell::fromValue($value, $styles[$index]),
            $values,
            array_keys($values),
        );
    }

    /**
     * The style of each column, aligned with `headers()`: Text for text columns, `dd-mm-yyyy` for the date and none
     * (General) for the value.
     *
     * @return array<int, Style|null>
     */
    private function columnStyles(): array
    {
        $text = (new Style)->setFormat('@');
        $date = (new Style)->setFormat('dd-mm-yyyy');

        return array_map(
            fn (string $column): ?Style => match (true) {
                in_array($column, self::NUMBER_COLUMNS, true) => null,
                in_array($column, self::DATE_COLUMNS, true) => $date,
                default => $text,
            },
            $this->headers(),
        );
    }
}
