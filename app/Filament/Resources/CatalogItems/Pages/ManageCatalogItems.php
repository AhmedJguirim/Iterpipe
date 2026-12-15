<?php

namespace App\Filament\Resources\CatalogItems\Pages;

use App\Filament\Actions\ExportCatalogItemsAction;
use App\Filament\Resources\CatalogItems\CatalogItemResource;
use App\Filament\Support\Concerns\ResolvesReadableTableRecordKeys;
use App\Filament\Support\Concerns\SanitizesTableSearch;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCatalogItems extends ManageRecords
{
    use ResolvesReadableTableRecordKeys;
    use SanitizesTableSearch;

    protected static string $resource = CatalogItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ExportCatalogItemsAction::forList(),
            CreateAction::make()
                ->authorize('create')
                ->label('New item')
                ->modalHeading('New catalog item')
                ->createAnother(false)
                ->successNotificationTitle('Item added'),
        ];
    }
}
