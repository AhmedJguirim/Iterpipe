<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Filament\Actions\ExportInvoicesAction;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\RecurringInvoices\RecurringInvoiceResource;
use App\Filament\Support\AbilityCheck;
use App\Filament\Support\Concerns\ResolvesReadableTableRecordKeys;
use App\Filament\Support\Concerns\SanitizesTableSearch;
use App\Models\RecurringInvoice;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListInvoices extends ListRecords
{
    use ResolvesReadableTableRecordKeys;
    use SanitizesTableSearch;

    protected static string $resource = InvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('recurringInvoices')
                ->authorize(AbilityCheck::for('viewAny', RecurringInvoice::class))
                ->label('Recurring invoices')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->url(RecurringInvoiceResource::getUrl('index')),
            ExportInvoicesAction::forList(),
        ];
    }
}
