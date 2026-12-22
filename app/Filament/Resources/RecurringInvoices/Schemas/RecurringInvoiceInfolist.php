<?php

namespace App\Filament\Resources\RecurringInvoices\Schemas;

use App\Enums\Currency;
use App\Enums\RecurringInvoiceState;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use App\Services\Invoices\RecurringInvoiceGenerator;
use App\Services\Invoices\RecurringInvoices;
use App\Support\LineMath;
use Carbon\CarbonInterface;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class RecurringInvoiceInfolist
{
    private const SHOWN_INVOICES = 12;

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Recurring invoice')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('state')
                            ->label('State')
                            ->state(fn (RecurringInvoice $record): RecurringInvoiceState => self::stateOf($record))
                            ->badge(),

                        TextEntry::make('reason')
                            ->label('Reason')
                            ->state(fn (RecurringInvoice $record): ?string => self::reason($record))
                            ->visible(fn (RecurringInvoice $record): bool => self::reason($record) !== null),

                        TextEntry::make('company.name')
                            ->label('Bill to')
                            ->state(fn (RecurringInvoice $record): ?string => self::partyLabel($record->company))
                            ->placeholder('—'),

                        TextEntry::make('contact.name')
                            ->label('Contact')
                            ->state(fn (RecurringInvoice $record): ?string => self::partyLabel($record->contact))
                            ->placeholder('—'),

                        TextEntry::make('deal.title')
                            ->label('Deal')
                            ->placeholder('No deal linked'),

                        TextEntry::make('currency')
                            ->label('Currency'),

                        TextEntry::make('payment_terms')
                            ->label('Payment Terms')
                            ->formatStateUsing(fn (int $state): string => BillingDocumentFields::PAYMENT_TERMS[$state] ?? "Net {$state}"),

                        TextEntry::make('day_of_month')
                            ->label('Every month on')
                            ->formatStateUsing(fn (int $state): string => "Day {$state}"),

                        TextEntry::make('starts_on')
                            ->label('Start on')
                            ->date(),

                        TextEntry::make('ends_on')
                            ->label('Ends')
                            ->date()
                            ->placeholder('—'),

                        TextEntry::make('next_issue_on')
                            ->label('Next draft')
                            ->state(fn (RecurringInvoice $record): CarbonInterface => $record->next_issue_on)
                            ->date()
                            ->visible(fn (RecurringInvoice $record): bool => in_array(self::stateOf($record), [RecurringInvoiceState::Active, RecurringInvoiceState::Blocked], true)),

                        TextEntry::make('invoices_created')
                            ->label('Created')
                            ->formatStateUsing(fn (RecurringInvoice $record): string => $record->max_invoices === null
                                ? (string) $record->invoices_created
                                : "{$record->invoices_created} of {$record->max_invoices}"),

                        TextEntry::make('creator.name')
                            ->label('Created by')
                            ->placeholder('—'),

                        TextEntry::make('notes')
                            ->label('Notes')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ]),

                Section::make('Lines')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('lines')
                            ->hiddenLabel()
                            ->placeholder('No lines yet.')
                            ->state(fn (RecurringInvoice $record) => $record->lines
                                ->each(fn (RecurringInvoiceLine $line) => $line->setRelation('recurringInvoice', $record)))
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
                                    ->state(fn (RecurringInvoiceLine $record): string => $record->displayQuantity())
                                    ->alignEnd(),

                                TextEntry::make('unit_price')
                                    ->money(fn (RecurringInvoiceLine $record): Currency => $record->recurringInvoice->currency, decimalPlaces: 2)
                                    ->alignEnd(),

                                TextEntry::make('tax_rate')
                                    ->state(fn (RecurringInvoiceLine $record): string => $record->displayTaxRate())
                                    ->alignEnd(),

                                TextEntry::make('line_total')
                                    ->state(fn (RecurringInvoiceLine $record): float => (LineMath::previewLineCents((string) $record->quantity, (string) $record->unit_price) ?? 0) / 100)
                                    ->money(fn (RecurringInvoiceLine $record): Currency => $record->recurringInvoice->currency, decimalPlaces: 2)
                                    ->alignEnd(),
                            ]),

                        TextEntry::make('lines_subtotal')
                            ->label('Subtotal')
                            ->state(fn (RecurringInvoice $record): float => $record->totals()['subtotal'] / 100)
                            ->money(fn (RecurringInvoice $record): Currency => $record->currency, decimalPlaces: 2),

                        TextEntry::make('lines_tax')
                            ->label('Tax')
                            ->state(fn (RecurringInvoice $record): float => $record->totals()['tax'] / 100)
                            ->money(fn (RecurringInvoice $record): Currency => $record->currency, decimalPlaces: 2),

                        TextEntry::make('lines_total')
                            ->label('Total')
                            ->weight('bold')
                            ->state(fn (RecurringInvoice $record): float => $record->totals()['total'] / 100)
                            ->money(fn (RecurringInvoice $record): Currency => $record->currency, decimalPlaces: 2),

                        TextEntry::make('tax_exempt_note')
                            ->label('VAT exempt note')
                            ->visible(fn (RecurringInvoice $record): bool => filled($record->tax_exempt_note)),
                    ]),

                Section::make('Invoices')
                    ->columnSpanFull()
                    ->visible(fn (RecurringInvoice $record): bool => $record->invoices()->exists())
                    ->description(fn (RecurringInvoice $record): ?string => $record->invoices()->count() > self::SHOWN_INVOICES
                        ? 'The '.self::SHOWN_INVOICES.' most recent invoices are shown.'
                        : null)
                    ->schema([
                        RepeatableEntry::make('invoices')
                            ->hiddenLabel()
                            ->state(fn (RecurringInvoice $record) => $record->invoices()
                                ->orderByDesc('recurring_period')
                                ->orderByDesc('id')
                                ->limit(self::SHOWN_INVOICES)
                                ->get())
                            ->table([
                                TableColumn::make('Invoice #'),
                                TableColumn::make('Issued'),
                                TableColumn::make('Amount'),
                                TableColumn::make('Status'),
                            ])
                            ->schema([
                                TextEntry::make('invoice_number')
                                    ->url(fn (Invoice $record): string => InvoiceResource::getUrl('view', ['record' => $record])),

                                TextEntry::make('issued_at')
                                    ->date(),

                                TextEntry::make('amount')
                                    ->money(fn (Invoice $record): Currency => $record->currency, decimalPlaces: 2),

                                TextEntry::make('status')
                                    ->badge(),
                            ]),
                    ]),
            ]);
    }

    /**
     * Why no draft is made now, shown for a paused or blocked template; null when there is nothing to say.
     */
    private static function reason(RecurringInvoice $record): ?string
    {
        if (! in_array(self::stateOf($record), [RecurringInvoiceState::Blocked, RecurringInvoiceState::Paused], true)) {
            return null;
        }

        return app(RecurringInvoiceGenerator::class)->blockedReason($record);
    }

    private static function stateOf(RecurringInvoice $record): RecurringInvoiceState
    {
        return app(RecurringInvoices::class)->stateOf($record);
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
