<?php

namespace App\Services;

use App\Enums\ExportFormat;
use App\Models\CatalogItem;
use App\Services\Exports\ExportCells;
use App\Services\Exports\ExportFileWriter;
use App\Support\LocalTime;

/**
 * Writes catalog items to a spreadsheet: the stored values as they are (an empty description stays empty, an empty tax
 * rate means "the document default"), timestamps in the organization timezone (named in their header). Formula safety
 * is that of {@see ExportCells}.
 */
class CatalogItemExportWriter
{
    /** The columns in file order; the two timestamp columns get the timezone appended to their header. */
    public const COLUMNS = [
        'id',
        'name',
        'description',
        'unit price',
        'currency',
        'tax rate',
        'archived',
        'created at',
        'updated at',
    ];

    private const TIMESTAMP_COLUMNS = ['created at', 'updated at'];

    private const TIMESTAMP_FORMAT = 'd-m-Y H:i';

    /**
     * @param  string  $timezone  A valid timezone identifier: the timezone of the organization.
     * @param  string  $currency  The ISO code of the home currency of the organization, written on every row.
     */
    public function __construct(private readonly string $timezone, private readonly string $currency) {}

    /** @return array<int, string> */
    public function headers(ExportFormat $format = ExportFormat::Xlsx): array
    {
        return ExportCells::headers(
            array_map(
                fn (string $column): string => in_array($column, self::TIMESTAMP_COLUMNS, true) ? "{$column} ({$this->timezone})" : $column,
                self::COLUMNS,
            ),
            $format,
        );
    }

    /**
     * The cells of one catalog item, in the order of `headers()`.
     *
     * @return array<int, string|int|float>
     */
    public function row(CatalogItem $item, ExportFormat $format): array
    {
        return ExportCells::row([
            (int) $item->id,
            (string) $item->name,
            (string) $item->description,
            ExportCells::money($item->unit_price, $format),
            $this->currency,
            $item->tax_rate === null ? '' : ExportCells::number($item->tax_rate, $format),
            $item->trashed() ? 'Yes' : 'No',
            (string) LocalTime::format($item->created_at, self::TIMESTAMP_FORMAT, $this->timezone),
            (string) LocalTime::format($item->updated_at, self::TIMESTAMP_FORMAT, $this->timezone),
        ], $format);
    }

    /**
     * Writes the header and the items of every chunk to the file; the type comes from its extension.
     *
     * @param  iterable<int, iterable<int, CatalogItem>>  $chunks
     * @return int The number of items written.
     */
    public function write(string $path, ExportFormat $format, iterable $chunks): int
    {
        return ExportFileWriter::write(
            $path,
            $this->headers($format),
            $chunks,
            fn (CatalogItem $item): array => $this->row($item, $format),
        );
    }
}
