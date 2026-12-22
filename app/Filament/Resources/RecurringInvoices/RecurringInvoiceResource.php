<?php

namespace App\Filament\Resources\RecurringInvoices;

use App\Filament\Resources\RecurringInvoices\Pages\EditRecurringInvoice;
use App\Filament\Resources\RecurringInvoices\Pages\ListRecurringInvoices;
use App\Filament\Resources\RecurringInvoices\Pages\ViewRecurringInvoice;
use App\Filament\Resources\RecurringInvoices\Schemas\RecurringInvoiceForm;
use App\Filament\Resources\RecurringInvoices\Schemas\RecurringInvoiceInfolist;
use App\Filament\Resources\RecurringInvoices\Tables\RecurringInvoicesTable;
use App\Filament\Support\Concerns\ResolvesReadableRecordKeys;
use App\Models\RecurringInvoice;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The recurring invoice templates. It has no menu item: the invoice list and page link to it.
 */
class RecurringInvoiceResource extends Resource
{
    use ResolvesReadableRecordKeys;

    protected static ?string $model = RecurringInvoice::class;

    protected static ?string $modelLabel = 'recurring invoice';

    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return RecurringInvoiceForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return RecurringInvoiceInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return RecurringInvoicesTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('organization_id', CurrentOrganization::get()->id)
            ->with(['contact', 'company', 'deal', 'lines']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRecurringInvoices::route('/'),
            'view' => ViewRecurringInvoice::route('/{record}'),
            'edit' => EditRecurringInvoice::route('/{record}/edit'),
        ];
    }
}
