<?php

namespace App\Filament\Resources\Quotes\Schemas;

use App\Enums\Currency;
use App\Models\Company;
use App\Models\Contact;
use App\Models\OutboundEmail;
use App\Models\Quote;
use App\Models\QuoteLine;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class QuoteInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Quote Summary')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('quote_number')
                            ->label('Quote #')
                            ->weight('bold'),

                        TextEntry::make('status')
                            ->badge(),

                        TextEntry::make('company.name')
                            ->label('Bill to')
                            ->state(fn (Quote $record): ?string => self::partyLabel($record->company))
                            ->placeholder('—'),

                        TextEntry::make('contact.name')
                            ->label('Contact')
                            ->state(fn (Quote $record): ?string => self::partyLabel($record->contact))
                            ->placeholder('—'),

                        TextEntry::make('deal.title')
                            ->label('Deal')
                            ->placeholder('No deal linked'),

                        TextEntry::make('currency')
                            ->label('Currency'),

                        TextEntry::make('issued_at')
                            ->label('Issued')
                            ->date(),

                        TextEntry::make('valid_until')
                            ->label('Valid until')
                            ->date(),

                        TextEntry::make('converted_at')
                            ->label('Converted')
                            ->dateTime('M j, Y g:i A')
                            ->visible(fn (Quote $record): bool => $record->isConverted()),

                        TextEntry::make('created_at')
                            ->label('Created')
                            ->dateTime('M j, Y g:i A'),

                        TextEntry::make('creator.name')
                            ->label('Created by')
                            ->placeholder('—'),

                        TextEntry::make('notes')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ]),

                Section::make('Lines')
                    ->schema([
                        RepeatableEntry::make('lines')
                            ->hiddenLabel()
                            ->placeholder('No lines yet.')
                            ->state(fn (Quote $record) => $record->lines
                                ->each(fn (QuoteLine $line) => $line->setRelation('quote', $record)))
                            ->table([
                                TableColumn::make('Description'),
                                TableColumn::make('Quantity')->alignEnd(),
                                TableColumn::make('Unit price')->alignEnd(),
                                TableColumn::make('Tax rate')->alignEnd(),
                                TableColumn::make('Total')->alignEnd(),
                            ])
                            ->schema([
                                TextEntry::make('description'),

                                TextEntry::make('quantity')
                                    ->state(fn (QuoteLine $record): string => $record->displayQuantity())
                                    ->alignEnd(),

                                TextEntry::make('unit_price')
                                    ->money(fn (QuoteLine $record): Currency => $record->quote->currency, decimalPlaces: 2)
                                    ->alignEnd(),

                                TextEntry::make('tax_rate')
                                    ->state(fn (QuoteLine $record): string => $record->displayTaxRate())
                                    ->alignEnd(),

                                TextEntry::make('line_total')
                                    ->money(fn (QuoteLine $record): Currency => $record->quote->currency, decimalPlaces: 2)
                                    ->alignEnd(),
                            ]),

                        TextEntry::make('lines_subtotal')
                            ->label('Subtotal')
                            ->state(fn (Quote $record): string => $record->subtotal())
                            ->money(fn (Quote $record): Currency => $record->currency, decimalPlaces: 2),

                        TextEntry::make('tax_total')
                            ->label('Tax')
                            ->money(fn (Quote $record): Currency => $record->currency, decimalPlaces: 2),

                        TextEntry::make('amount')
                            ->label('Total')
                            ->weight('bold')
                            ->money(fn (Quote $record): Currency => $record->currency, decimalPlaces: 2),

                        TextEntry::make('tax_exempt_note')
                            ->label('VAT exempt note')
                            ->visible(fn (Quote $record): bool => filled($record->tax_exempt_note)),
                    ]),

                Section::make('Emails')
                    ->visible(fn (Quote $record): bool => $record->outboundEmails()->exists())
                    ->description(fn (Quote $record): ?string => $record->outboundEmails()->count() > 50 ? 'The 50 most recent emails are shown.' : null)
                    ->schema([
                        RepeatableEntry::make('outboundEmails')
                            ->hiddenLabel()
                            ->state(fn (Quote $record) => $record->outboundEmails()->with('sender')->latest('created_at')->latest('id')->limit(50)->get())
                            ->table([
                                TableColumn::make('Date'),
                                TableColumn::make('To'),
                                TableColumn::make('Sent by'),
                                TableColumn::make('Status'),
                                TableColumn::make('Detail'),
                            ])
                            ->schema([
                                TextEntry::make('created_at')
                                    ->dateTime('M j, Y g:i A'),

                                TextEntry::make('recipient_email'),

                                TextEntry::make('sender.name')
                                    ->placeholder('Deleted user'),

                                TextEntry::make('status')
                                    ->badge(),

                                TextEntry::make('status_reason')
                                    ->state(fn (OutboundEmail $record): ?string => $record->statusReasonText())
                                    ->placeholder('—'),
                            ]),
                    ]),
            ]);
    }

    /**
     * The name of the contact or company, with " (deleted)" when it was deleted since.
     */
    private static function partyLabel(Contact|Company|null $party): ?string
    {
        if ($party === null) {
            return null;
        }

        return $party->name.($party->trashed() ? ' (deleted)' : '');
    }
}
