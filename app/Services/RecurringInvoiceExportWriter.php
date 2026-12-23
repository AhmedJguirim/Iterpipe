<?php

namespace App\Services;

use App\Enums\ExportFormat;
use App\Enums\RecurringInvoiceState;
use App\Models\RecurringInvoice;
use App\Services\Exports\ExportCells;
use App\Services\Exports\ExportFileWriter;
use App\Services\Imports\ImportCellParser;
use App\Services\Invoices\RecurringInvoices;
use App\Support\LineMath;
use App\Support\LocalTime;

/**
 * Writes recurring invoices to a spreadsheet, one row per template with the totals of one of its invoices (no line
 * details): ids and related ids with readable names, timestamps in the organization timezone (named in their header).
 * Formula safety is that of {@see ExportCells}.
 */
class RecurringInvoiceExportWriter
{
    /** The columns in file order; the three timestamp columns get the timezone appended to their header. */
    public const COLUMNS = [
        'id',
        'state',
        'currency',
        'subtotal',
        'tax',
        'amount',
        'payment terms (days)',
        'day of month',
        'starts on',
        'ends on',
        'next draft on',
        'invoices created',
        'max invoices',
        'contact id',
        'contact',
        'contact email',
        'deal id',
        'deal',
        'company id',
        'company',
        'created by',
        'notes',
        'tax exempt note',
        'paused at',
        'created at',
        'updated at',
    ];

    private const TIMESTAMP_COLUMNS = ['paused at', 'created at', 'updated at'];

    private const TIMESTAMP_FORMAT = 'd-m-Y H:i';

    /**
     * @param  string  $timezone  A valid timezone identifier: the timezone of the organization.
     */
    public function __construct(private readonly string $timezone) {}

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
     * The cells of one recurring invoice, in the order of `headers()`. It needs its `contact`, `company` (deleted ones
     * too), `deal`, `creator` and `lines` relations loaded. The next draft date is empty when no draft is coming (paused
     * or finished), like on the list.
     *
     * @return array<int, string|int|float>
     */
    public function row(RecurringInvoice $template, ExportFormat $format): array
    {
        $state = app(RecurringInvoices::class)->stateOf($template);
        $totals = $template->totals();
        $noDraftComing = in_array($state, [RecurringInvoiceState::Paused, RecurringInvoiceState::Finished], true);

        return ExportCells::row([
            (int) $template->id,
            (string) $state->getLabel(),
            (string) $template->currency->value,
            ExportCells::money(LineMath::decimal($totals['subtotal']), $format),
            ExportCells::money(LineMath::decimal($totals['tax']), $format),
            ExportCells::money(LineMath::decimal($totals['total']), $format),
            (int) $template->payment_terms,
            (int) $template->day_of_month,
            (string) $template->starts_on?->format(ImportCellParser::DATE_FORMAT),
            (string) $template->ends_on?->format(ImportCellParser::DATE_FORMAT),
            $noDraftComing ? '' : (string) $template->next_issue_on?->format(ImportCellParser::DATE_FORMAT),
            (int) $template->invoices_created,
            $template->max_invoices === null ? '' : (int) $template->max_invoices,
            $template->contact_id === null ? '' : (int) $template->contact_id,
            (string) $template->contact?->name,
            (string) $template->contact?->email,
            $template->deal === null ? '' : (int) $template->deal_id,
            (string) $template->deal?->title,
            $template->company_id === null ? '' : (int) $template->company_id,
            (string) $template->company?->name,
            (string) $template->creator?->email,
            (string) $template->notes,
            (string) $template->tax_exempt_note,
            (string) LocalTime::format($template->paused_at, self::TIMESTAMP_FORMAT, $this->timezone),
            (string) LocalTime::format($template->created_at, self::TIMESTAMP_FORMAT, $this->timezone),
            (string) LocalTime::format($template->updated_at, self::TIMESTAMP_FORMAT, $this->timezone),
        ], $format);
    }

    /**
     * Writes the header and the recurring invoices of every chunk to the file; the type comes from its extension.
     *
     * @param  iterable<int, iterable<int, RecurringInvoice>>  $chunks  Templates with the relations `row()` needs.
     * @return int The number of recurring invoices written.
     */
    public function write(string $path, ExportFormat $format, iterable $chunks): int
    {
        return ExportFileWriter::write(
            $path,
            $this->headers($format),
            $chunks,
            fn (RecurringInvoice $template): array => $this->row($template, $format),
        );
    }
}
