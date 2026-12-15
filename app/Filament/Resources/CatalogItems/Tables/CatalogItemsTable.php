<?php

namespace App\Filament\Resources\CatalogItems\Tables;

use App\Filament\Actions\ExportCatalogItemsAction;
use App\Filament\Resources\CatalogItems\Actions\CatalogItemDeletionActions;
use App\Filament\Resources\CatalogItems\Schemas\CatalogItemForm;
use App\Models\CatalogItem;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class CatalogItemsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('description')
                    ->label('Line description')
                    ->limit(60)
                    ->placeholder('Same as the name')
                    ->toggleable(),

                TextColumn::make('unit_price')
                    ->label('Unit price')
                    ->money(fn (): string => CurrentOrganization::get()->currencyCode(), decimalPlaces: 2)
                    ->sortable(),

                TextColumn::make('tax_rate')
                    ->label('Tax rate')
                    ->state(fn (CatalogItem $record): ?string => $record->displayTaxRate())
                    ->placeholder('Document default'),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->filters([
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make()
                    ->using(fn (CatalogItem $record, array $data, EditAction $action): CatalogItem => CatalogItemForm::saveUnlessNameTaken($record->fill($data), $action)),
                CatalogItemDeletionActions::delete(),
                CatalogItemDeletionActions::restore(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    ExportCatalogItemsAction::forSelection(),
                    CatalogItemDeletionActions::deleteBulk(),
                    CatalogItemDeletionActions::restoreBulk(),
                ]),
            ])
            ->emptyStateHeading('No products or services yet')
            ->emptyStateDescription('Save what you bill often, for example "Consulting day" at 650.00, with its price and tax rate. You will pick them when you add lines to an invoice or a quote.')
            ->emptyStateIcon(Heroicon::OutlinedCube);
    }
}
