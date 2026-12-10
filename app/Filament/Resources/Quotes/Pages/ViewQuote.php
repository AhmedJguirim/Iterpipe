<?php

namespace App\Filament\Resources\Quotes\Pages;

use App\Filament\Resources\Quotes\Actions\ConvertQuoteToInvoiceAction;
use App\Filament\Resources\Quotes\Actions\QuoteStatusActions;
use App\Filament\Resources\Quotes\Actions\SendQuoteAction;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Quote;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * @method Quote getRecord()
 */
class ViewQuote extends ViewRecord
{
    protected static string $resource = QuoteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadPdf')
                ->authorize('view')
                ->label('Download PDF')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->url(fn (): string => route('quotes.pdf', $this->getRecord()))
                ->openUrlInNewTab(),
            SendQuoteAction::make(),
            ...QuoteStatusActions::all(),
            ConvertQuoteToInvoiceAction::make(),
            ConvertQuoteToInvoiceAction::viewInvoice(),
            EditAction::make(),
        ];
    }
}
