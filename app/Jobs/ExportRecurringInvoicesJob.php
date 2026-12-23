<?php

namespace App\Jobs;

use App\Enums\ExportFormat;
use App\Jobs\Concerns\DeliversExport;
use App\Jobs\Contracts\HasImportExportSlot;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Services\RecurringInvoiceExportWriter;
use Generator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;

/**
 * Writes the given recurring invoices to a spreadsheet and tells the user when it is ready to download.
 *
 * It runs on the `exports` queue of the long-running connection (a Horizon supervisor listens there, with a timeout
 * above the one of this job) and reads the recurring invoices 500 at a time, in the order of the given ids.
 */
class ExportRecurringInvoicesJob implements HasImportExportSlot, ShouldQueue
{
    use DeliversExport;
    use Queueable;

    private const CHUNK_SIZE = 500;

    /**
     * @param  array<int, int>  $recurringInvoiceIds  In the order of the file.
     * @param  string  $format  A value of {@see ExportFormat}.
     * @param  string  $downloadName  The file name the user gets, with its extension.
     */
    public function __construct(
        private readonly array $recurringInvoiceIds,
        private readonly int $organizationId,
        private readonly int $userId,
        private readonly string $format,
        private readonly string $downloadName,
    ) {
        $this->prepareExportQueue();
    }

    protected function exportFilePrefix(): string
    {
        return 'recurringinvoices';
    }

    protected function exportNoun(): string
    {
        return 'recurring invoice';
    }

    protected function writeExport(string $temporaryPath, ExportFormat $format): int
    {
        $organization = Organization::find($this->organizationId);

        $writer = new RecurringInvoiceExportWriter(Organization::validTimezoneOrUtc($organization?->timezone));

        return $writer->write($temporaryPath, $format, $this->chunks());
    }

    /**
     * The recurring invoices of the export, one chunk at a time, in the order of the ids. One that was deleted, or that
     * belongs to another organization, is skipped.
     *
     * @return Generator<int, Collection<int, RecurringInvoice>>
     */
    private function chunks(): Generator
    {
        $positions = array_flip($this->recurringInvoiceIds);

        foreach (array_chunk($this->recurringInvoiceIds, self::CHUNK_SIZE) as $ids) {
            yield RecurringInvoice::query()
                ->forOrganization($this->organizationId)
                ->with(['contact', 'company', 'deal', 'creator', 'lines'])
                ->whereIn('id', $ids)
                ->get()
                ->sortBy(fn (RecurringInvoice $template): int => $positions[$template->getKey()])
                ->values();
        }
    }
}
