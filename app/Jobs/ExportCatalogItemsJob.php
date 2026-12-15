<?php

namespace App\Jobs;

use App\Enums\Currency;
use App\Enums\ExportFormat;
use App\Jobs\Concerns\DeliversExport;
use App\Jobs\Contracts\HasImportExportSlot;
use App\Models\CatalogItem;
use App\Models\Organization;
use App\Services\CatalogItemExportWriter;
use Generator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;

/**
 * Writes the given catalog items to a spreadsheet and tells the user when it is ready to download.
 *
 * It runs on the `exports` queue of the long-running connection (a Horizon supervisor listens there, with a timeout
 * above the one of this job) and reads the items 500 at a time, in the order of the given ids.
 */
class ExportCatalogItemsJob implements HasImportExportSlot, ShouldQueue
{
    use DeliversExport;
    use Queueable;

    private const CHUNK_SIZE = 500;

    /**
     * @param  array<int, int>  $itemIds  In the order of the file.
     * @param  string  $format  A value of {@see ExportFormat}.
     * @param  string  $downloadName  The file name the user gets, with its extension.
     */
    public function __construct(
        private readonly array $itemIds,
        private readonly int $organizationId,
        private readonly int $userId,
        private readonly string $format,
        private readonly string $downloadName,
    ) {
        $this->prepareExportQueue();
    }

    protected function exportFilePrefix(): string
    {
        return 'catalog';
    }

    protected function exportNoun(): string
    {
        return 'catalog item';
    }

    protected function writeExport(string $temporaryPath, ExportFormat $format): int
    {
        $organization = Organization::find($this->organizationId);

        $writer = new CatalogItemExportWriter(
            Organization::validTimezoneOrUtc($organization?->timezone),
            $organization?->currencyCode() ?? Currency::Usd->value,
        );

        return $writer->write($temporaryPath, $format, $this->chunks());
    }

    /**
     * The items of the export, one chunk at a time, in the order of the ids. Archived items are exported (the list can
     * show them); an item that no longer exists, or that belongs to another organization, is skipped.
     *
     * @return Generator<int, Collection<int, CatalogItem>>
     */
    private function chunks(): Generator
    {
        $positions = array_flip($this->itemIds);

        foreach (array_chunk($this->itemIds, self::CHUNK_SIZE) as $ids) {
            yield CatalogItem::query()
                ->forOrganization($this->organizationId)
                ->withTrashed()
                ->whereIn('id', $ids)
                ->get()
                ->sortBy(fn (CatalogItem $item): int => $positions[$item->getKey()])
                ->values();
        }
    }
}
