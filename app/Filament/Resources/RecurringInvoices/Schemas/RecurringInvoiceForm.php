<?php

namespace App\Filament\Resources\RecurringInvoices\Schemas;

use App\Filament\Support\BillingDocumentFields;
use App\Models\RecurringInvoice;
use App\Support\LocalTime;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * The edit form of a recurring invoice template. The currency and the start date are shown only; the write goes through
 * `App\Services\Invoices\RecurringInvoices::update()`, which checks everything again on locked rows.
 */
class RecurringInvoiceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Content')
                    ->description('Changes apply to the next drafts. Invoices already created don\'t change.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        BillingDocumentFields::companySelect(fn (): bool => false, ''),

                        BillingDocumentFields::contactSelect(fn (): bool => false),

                        BillingDocumentFields::dealSelect(),

                        Select::make('currency')
                            ->label('Currency')
                            ->options(fn (?RecurringInvoice $record): array => BillingDocumentFields::currencyOptions($record))
                            ->selectablePlaceholder(false)
                            ->disabled()
                            ->dehydrated(false)
                            ->helperText('The currency can\'t change. Make another invoice recurring for a different currency.'),

                        Select::make('payment_terms')
                            ->label('Payment Terms')
                            ->options(BillingDocumentFields::PAYMENT_TERMS)
                            ->required(),

                        BillingDocumentFields::defaultTaxRateInput(fn (): ?string => null),

                        BillingDocumentFields::linesRepeater('invoice', fn (): ?string => null),

                        ...BillingDocumentFields::totalsEntries(fn (): ?string => null),

                        Textarea::make('tax_exempt_note')
                            ->label('VAT exempt note')
                            ->validationAttribute('VAT exempt note')
                            ->rows(2)
                            ->maxLength(500)
                            ->nullable()
                            ->columnSpanFull()
                            ->helperText('Printed under the totals, e.g. when no VAT applies.')
                            ->dehydrateStateUsing(fn (?string $state): ?string => filled(trim((string) $state)) ? trim((string) $state) : null),

                        Textarea::make('notes')
                            ->label('Notes')
                            ->rows(4)
                            ->nullable()
                            ->columnSpanFull(),
                    ]),

                Section::make('Schedule')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        DatePicker::make('starts_on')
                            ->label('Start on')
                            ->disabled()
                            ->dehydrated(false),

                        TextInput::make('day_of_month')
                            ->label('Day of the month')
                            ->required()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(31)
                            ->helperText('In a shorter month, the invoice is dated the last day of that month.'),

                        DatePicker::make('ends_on')
                            ->label('End on (optional)')
                            ->minDate(fn (?RecurringInvoice $record): ?string => $record?->starts_on->toDateString())
                            ->maxDate(LocalTime::LATEST_FILTER_DATE)
                            ->validationMessages([
                                'after_or_equal' => 'The end date can\'t be before the start date.',
                                'before_or_equal' => 'Choose an earlier end date.',
                            ]),

                        TextInput::make('max_invoices')
                            ->label('Number of invoices to create (optional)')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(120)
                            ->helperText(fn (?RecurringInvoice $record): string => ($record->invoices_created ?? 0).' created so far.'),
                    ]),
            ]);
    }
}
