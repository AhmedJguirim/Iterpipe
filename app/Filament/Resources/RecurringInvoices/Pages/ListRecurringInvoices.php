<?php

namespace App\Filament\Resources\RecurringInvoices\Pages;

use App\Filament\Actions\ExportRecurringInvoicesAction;
use App\Filament\Resources\RecurringInvoices\RecurringInvoiceResource;
use App\Filament\Support\Concerns\ResolvesReadableTableRecordKeys;
use App\Filament\Support\Concerns\SanitizesTableSearch;
use Filament\Resources\Pages\ListRecords;

class ListRecurringInvoices extends ListRecords
{
    use ResolvesReadableTableRecordKeys;
    use SanitizesTableSearch;

    protected static string $resource = RecurringInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ExportRecurringInvoicesAction::forList(),
        ];
    }
}
