<?php

namespace App\Filament\Resources\Invoices\Schemas;

use App\Enums\Currency;
use App\Enums\InvoicePaymentKind;
use App\Enums\InvoiceStatus;
use App\Enums\RecurringInvoiceState;
use App\Filament\Resources\RecurringInvoices\RecurringInvoiceResource;
use App\Filament\Support\AbilityCheck;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\OutboundEmail;
use App\Models\RecurringInvoice;
use App\Services\Invoices\RecurringInvoiceGenerator;
use App\Services\Invoices\RecurringInvoices;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class InvoiceInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Invoice Summary')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('invoice_number')
                            ->label('Invoice #')
                            ->weight('bold'),

                        TextEntry::make('status')
                            ->badge(),

                        TextEntry::make('company.name')
                            ->label('Bill to')
                            ->state(fn (Invoice $record): ?string => $record->companyLabel())
                            ->placeholder('—'),

                        TextEntry::make('billing_address')
                            ->label('Billing address')
                            ->state(fn (Invoice $record): array => $record->billingAddressLines())
                            ->listWithLineBreaks()
                            ->placeholder('No address')
                            ->helperText(fn (Invoice $record): string => $record->status === InvoiceStatus::Draft
                                ? 'Read from the company until the invoice is issued.'
                                : 'Saved when the invoice was issued.')
                            ->visible(fn (Invoice $record): bool => $record->company_id !== null),

                        TextEntry::make('contact.name')
                            ->label('Contact')
                            ->state(fn (Invoice $record): ?string => $record->contactLabel())
                            ->placeholder('—'),

                        TextEntry::make('deal.title')
                            ->label('Deal')
                            ->placeholder('No deal linked'),

                        TextEntry::make('amount')
                            ->money(fn (Invoice $record): Currency => $record->currency, decimalPlaces: 2)
                            ->label('Amount'),

                        TextEntry::make('amount_paid')
                            ->money(fn (Invoice $record): Currency => $record->currency, decimalPlaces: 2)
                            ->label('Amount Paid'),

                        TextEntry::make('exchange_rate')
                            ->label('Exchange rate')
                            ->visible(fn (Invoice $record): bool => $record->exchange_rate !== null
                                && $record->currency->value !== self::homeCurrencyCode())
                            ->state(fn (Invoice $record): string => '1 '.$record->currency->value.' = '
                                .rtrim(rtrim((string) $record->exchange_rate, '0'), '.').' '.self::homeCurrencyCode()),

                        TextEntry::make('payment_terms')
                            ->label('Payment Terms')
                            ->formatStateUsing(fn (?int $state): string => match ($state) {
                                0 => 'Due on Receipt',
                                default => "Net {$state}",
                            }),

                        TextEntry::make('balance')
                            ->label('Balance Due')
                            ->state(fn (Invoice $record): string => number_format((float) $record->amount - (float) $record->amount_paid, 2).' '.$record->currency->value)
                            ->color(fn ($record): ?string => (float) $record->amount - (float) $record->amount_paid > 0 ? 'danger' : 'success'),

                        TextEntry::make('issued_at')
                            ->label('Issued')
                            ->date(),

                        TextEntry::make('due_at')
                            ->label('Due')
                            ->date(),

                        TextEntry::make('paid_at')
                            ->label('Paid')
                            ->date()
                            ->placeholder('—'),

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

                self::recurringSection(),

                Section::make('Lines')
                    ->schema([
                        RepeatableEntry::make('lines')
                            ->hiddenLabel()
                            ->state(fn (Invoice $record) => $record->displayLines()
                                ->each(fn (InvoiceLine $line) => $line->setRelation('invoice', $record)))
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
                                    ->state(fn (InvoiceLine $record): string => $record->displayQuantity())
                                    ->alignEnd(),

                                TextEntry::make('unit_price')
                                    ->state(fn (InvoiceLine $record): string => $record->invoice->formatMoney($record->unit_price))
                                    ->alignEnd(),

                                TextEntry::make('tax_rate')
                                    ->state(fn (InvoiceLine $record): string => $record->displayTaxRate())
                                    ->alignEnd(),

                                TextEntry::make('line_total')
                                    ->state(fn (InvoiceLine $record): string => $record->invoice->formatMoney($record->line_total))
                                    ->alignEnd(),
                            ]),

                        TextEntry::make('lines_subtotal')
                            ->label('Subtotal')
                            ->state(fn (Invoice $record): string => $record->formatMoney($record->subtotal())),

                        TextEntry::make('lines_tax')
                            ->label('Tax')
                            ->state(fn (Invoice $record): string => $record->formatMoney($record->tax_total)),

                        TextEntry::make('lines_total')
                            ->label('Total')
                            ->state(fn (Invoice $record): string => $record->formatMoney($record->amount))
                            ->weight('bold'),

                        TextEntry::make('tax_exempt_note')
                            ->label('VAT exempt note')
                            ->visible(fn (Invoice $record): bool => filled($record->tax_exempt_note)),
                    ]),

                Section::make('Payments')
                    ->visible(fn (Invoice $record): bool => $record->payments()->exists())
                    ->schema([
                        RepeatableEntry::make('payments')
                            ->hiddenLabel()
                            ->state(fn (Invoice $record) => $record->payments()->with('recordedBy')->orderBy('paid_on')->orderBy('id')->get()
                                ->each(fn (InvoicePayment $payment) => $payment->setRelation('invoice', $record)))
                            ->table([
                                TableColumn::make('Date'),
                                TableColumn::make('Type'),
                                TableColumn::make('Amount'),
                                TableColumn::make('Method'),
                                TableColumn::make('Reference'),
                                TableColumn::make('Recorded by'),
                            ])
                            ->schema([
                                TextEntry::make('paid_on')
                                    ->date(),

                                TextEntry::make('kind')
                                    ->badge(),

                                TextEntry::make('amount')
                                    ->state(fn (InvoicePayment $record): float => $record->kind === InvoicePaymentKind::Refund
                                        ? -(float) $record->amount
                                        : (float) $record->amount)
                                    ->money(fn (InvoicePayment $record): Currency => $record->invoice->currency, decimalPlaces: 2),

                                TextEntry::make('method')
                                    ->placeholder('—'),

                                TextEntry::make('reference')
                                    ->placeholder('—'),

                                TextEntry::make('recordedBy.name')
                                    ->placeholder('—'),
                            ]),
                    ]),

                Section::make('Emails')
                    ->visible(fn (Invoice $record): bool => $record->outboundEmails()->exists())
                    ->description(fn (Invoice $record): ?string => $record->outboundEmails()->count() > 50 ? 'The 50 most recent emails are shown.' : null)
                    ->schema([
                        RepeatableEntry::make('outboundEmails')
                            ->hiddenLabel()
                            ->state(fn (Invoice $record) => $record->outboundEmails()->with('sender')->latest('created_at')->latest('id')->limit(50)->get())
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
     * The recurring invoice this invoice belongs to (the template may have been deleted since).
     */
    private static function recurringSection(): Section
    {
        return Section::make('Recurring')
            ->columns(2)
            ->visible(fn (Invoice $record): bool => $record->recurring_period !== null)
            ->headerActions([
                Action::make('recurringInvoices')
                    ->authorize(AbilityCheck::for('viewAny', RecurringInvoice::class))
                    ->label('Recurring invoices')
                    ->url(fn (): string => RecurringInvoiceResource::getUrl('index'))
                    ->visible(fn (Invoice $record): bool => $record->recurringInvoice !== null),
            ])
            ->schema([
                TextEntry::make('recurring_state')
                    ->label('State')
                    ->state(fn (Invoice $record): RecurringInvoiceState|string => self::recurringState($record)
                        ?? 'The recurring invoice was deleted.')
                    ->badge(fn (Invoice $record): bool => $record->recurringInvoice !== null),

                TextEntry::make('recurring_next_draft')
                    ->label('Next draft')
                    ->state(fn (Invoice $record): ?CarbonInterface => $record->recurringInvoice?->next_issue_on)
                    ->date()
                    ->visible(fn (Invoice $record): bool => in_array(self::recurringState($record), [RecurringInvoiceState::Active, RecurringInvoiceState::Blocked], true)),

                TextEntry::make('recurring_reason')
                    ->label('Reason')
                    ->state(fn (Invoice $record): ?string => $record->recurringInvoice === null
                        ? null
                        : app(RecurringInvoiceGenerator::class)->blockedReason($record->recurringInvoice))
                    ->visible(fn (Invoice $record): bool => self::recurringState($record) === RecurringInvoiceState::Blocked),

                TextEntry::make('recurring_created_late')
                    ->label('Created late')
                    ->state(fn (Invoice $record): string => $record->status === InvoiceStatus::Draft
                        ? 'This draft was created after its issue date. Check the dates before you send it.'
                        : 'This invoice was created after its issue date.')
                    ->visible(fn (Invoice $record): bool => $record->recurring_late)
                    ->columnSpanFull(),
            ]);
    }

    private static function recurringState(Invoice $record): ?RecurringInvoiceState
    {
        $template = $record->recurringInvoice;

        return $template === null ? null : app(RecurringInvoices::class)->stateOf($template);
    }

    private static function homeCurrencyCode(): string
    {
        return CurrentOrganization::find()?->currencyCode() ?? 'USD';
    }
}
