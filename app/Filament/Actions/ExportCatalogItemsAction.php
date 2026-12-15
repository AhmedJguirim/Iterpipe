<?php

namespace App\Filament\Actions;

use App\Filament\Actions\Concerns\QueuesExports;
use App\Jobs\ExportCatalogItemsJob;
use App\Models\CatalogItem;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * The two ways to export catalog items from the Products & services list: everything the table shows (search, filters and sort
 * applied, across all pages), or the selected rows. Both queue an `ExportCatalogItemsJob`.
 */
class ExportCatalogItemsAction
{
    use QueuesExports;

    public static function forList(): Action
    {
        return Action::make('exportCatalogItems')
            ->authorize('export')
            ->label('Export')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->modalHeading('Export catalog items')
            ->modalDescription('Exports the items the list shows now, across all pages.')
            ->schema([self::exportFormatField()])
            ->action(function (array $data, HasTable $livewire): void {
                $ids = $livewire->getFilteredSortedTableQuery()
                    ->pluck('catalog_items.id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();

                self::queueExport($ids, self::exportFormatOf($data), 'catalog-items', ExportCatalogItemsJob::class);
            });
    }

    public static function forSelection(): BulkAction
    {
        return BulkAction::make('exportSelected')
            ->authorize('export')
            ->authorizeIndividualRecords('export')
            ->label('Export selected')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->modalHeading('Export selected catalog items')
            ->schema([self::exportFormatField()])
            ->action(function (Collection $records, array $data): void {
                /** @var EloquentCollection<int, CatalogItem> $records */
                self::queueExport($records->modelKeys(), self::exportFormatOf($data), 'catalog-items', ExportCatalogItemsJob::class);
            })
            ->deselectRecordsAfterCompletion();
    }
}
