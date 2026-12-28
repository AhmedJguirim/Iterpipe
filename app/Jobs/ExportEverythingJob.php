<?php

namespace App\Jobs;

use App\Enums\Currency;
use App\Enums\ExportFormat;
use App\Jobs\Concerns\DeliversExport;
use App\Jobs\Contracts\HasImportExportSlot;
use App\Models\Organization;
use App\Services\Exports\OrganizationArchiveWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Writes every kind of record of the organization to one ZIP (see {@see OrganizationArchiveWriter}) and tells the owner
 * when it is ready to download (FEAT-221). The link lives 24 hours; the stored file is pruned like the other exports.
 *
 * It runs on the `exports` queue of the long-running connection (a Horizon supervisor listens there, with a timeout
 * above the one of this job). The download and the end of this job check that the user is still the owner.
 */
class ExportEverythingJob implements HasImportExportSlot, ShouldQueue
{
    use DeliversExport;
    use Queueable;

    /**
     * @param  array<int, int>  $ids  Unused: the archive reads every record of the organization; `queueExport()` passes the organization id.
     * @param  string  $format  A value of {@see ExportFormat}.
     * @param  string  $downloadName  The file name the user gets, with its extension.
     */
    public function __construct(
        private readonly array $ids,
        private readonly int $organizationId,
        private readonly int $userId,
        private readonly string $format,
        private readonly string $downloadName,
    ) {
        $this->prepareExportQueue();
    }

    protected function exportFilePrefix(): string
    {
        return 'everything';
    }

    protected function exportNoun(): string
    {
        return 'record';
    }

    protected function exportFileExtension(ExportFormat $format): string
    {
        return 'zip';
    }

    protected function writeExport(string $temporaryPath, ExportFormat $format): int
    {
        $organization = Organization::find($this->organizationId);

        $writer = new OrganizationArchiveWriter(
            $this->organizationId,
            Organization::validTimezoneOrUtc($organization?->timezone),
            $organization?->currencyCode() ?? Currency::Usd->value,
        );

        return $writer->write($temporaryPath, $format);
    }
}
