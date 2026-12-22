<?php

namespace App\Filament\Resources\Invoices\Schemas;

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Invoice;
use App\Services\Invoices\InvoiceLedger;
use App\Services\Invoices\InvoiceLines;
use App\Services\Invoices\InvoiceNumbers;
use App\Support\LocalTime;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

class InvoiceForm
{
    private const STATUS_REFUSAL = 'Only the owner, an admin or the person who created this invoice can change its status.';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                BillingDocumentFields::companySelect(
                    fn (?Invoice $record): bool => self::isIssued($record),
                    "The company billed can't change once the invoice is issued.",
                ),

                BillingDocumentFields::contactSelect(fn (?Invoice $record): bool => self::isIssued($record)),

                BillingDocumentFields::dealSelect(),

                TextInput::make('invoice_number')
                    ->label('Invoice #')
                    ->default(fn (): ?string => ($organization = CurrentOrganization::find()) !== null
                        ? InvoiceNumbers::preview($organization)
                        : null)
                    ->disabled()
                    ->dehydrated(false)
                    ->helperText(fn (string $operation): ?string => $operation === 'create'
                        ? 'The final number is assigned when you save.'
                        : null),

                Select::make('currency')
                    ->label('Currency')
                    ->options(fn (?Invoice $record): array => BillingDocumentFields::currencyOptions($record))
                    ->default(fn (): string => BillingDocumentFields::homeCurrencyCode())
                    ->required()
                    ->selectablePlaceholder(false)
                    ->live()
                    ->disabled(fn (?Invoice $record): bool => self::isIssued($record))
                    ->helperText(fn (?Invoice $record): ?string => self::isIssued($record)
                        ? "The currency and exchange rate can't change once the invoice is issued."
                        : null)
                    ->afterStateUpdated(function (?string $state, Set $set): void {
                        $currency = Currency::tryFrom((string) $state);

                        if ($currency === null || $currency->value === BillingDocumentFields::homeCurrencyCode()) {
                            $set('exchange_rate', null);

                            return;
                        }

                        $set('exchange_rate', Invoice::latestExchangeRate($currency));
                    }),

                self::exchangeRateField(fn (Get $get): string => '1 '.BillingDocumentFields::currencyCode($get('currency')).' =')
                    ->visible(fn (Get $get): bool => BillingDocumentFields::currencyCode($get('currency')) !== BillingDocumentFields::homeCurrencyCode())
                    ->required(fn (Get $get): bool => self::issuesInvoice($get('status')))
                    ->disabled(fn (?Invoice $record): bool => self::isIssued($record))
                    ->afterStateHydrated(function (TextInput $component, mixed $state, ?Invoice $record): void {
                        if ($state !== null) {
                            $component->state(Invoice::trimExchangeRate((string) $state));

                            return;
                        }

                        if ($record?->status === InvoiceStatus::Draft && $record->currency->value !== BillingDocumentFields::homeCurrencyCode()) {
                            $component->state(Invoice::latestExchangeRate($record->currency));
                        }
                    }),

                Select::make('payment_terms')
                    ->label('Payment Terms')
                    ->options(BillingDocumentFields::PAYMENT_TERMS)
                    ->default(30)
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                        $issuedAt = $get('issued_at');

                        if (! $issuedAt || $state === null) {
                            return;
                        }

                        $set('due_at', now()->parse($issuedAt)->addDays((int) $state)->format('Y-m-d'));
                    }),

                Select::make('status')
                    ->options(fn (?Invoice $record): array => self::statusOptions($record))
                    ->default(InvoiceStatus::Draft)
                    ->required()
                    ->disabled(fn (?Invoice $record): bool => self::isSetByPayments($record))
                    ->helperText(fn (?Invoice $record): ?string => match (true) {
                        self::isSetByPayments($record) => 'Set by the payments recorded.',
                        ! self::canChangeStatus($record) => self::STATUS_REFUSAL,
                        default => null,
                    })
                    ->validationMessages(['in' => fn (?Invoice $record): ?string => self::canChangeStatus($record) ? null : self::STATUS_REFUSAL])
                    ->hiddenOn('create'),

                DatePicker::make('issued_at')
                    ->label('Issued')
                    ->default(fn (): string => LocalTime::todayDate())
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                        if (! $state) {
                            return;
                        }

                        $terms = (int) ($get('payment_terms') ?? 30);
                        $set('due_at', now()->parse($state)->addDays($terms)->format('Y-m-d'));
                    }),

                DatePicker::make('due_at')
                    ->label('Due')
                    ->required()
                    ->default(fn (): string => LocalTime::now()->addDays(30)->toDateString()),

                BillingDocumentFields::defaultTaxRateInput(fn (?Invoice $record): ?string => self::linesLockReason($record)),

                BillingDocumentFields::linesRepeater('invoice', fn (?Invoice $record): ?string => self::linesLockReason($record)),

                ...BillingDocumentFields::totalsEntries(fn (?Invoice $record): ?string => self::linesLockReason($record)),

                Textarea::make('tax_exempt_note')
                    ->label('VAT exempt note')
                    ->validationAttribute('VAT exempt note')
                    ->rows(2)
                    ->maxLength(500)
                    ->nullable()
                    ->columnSpanFull()
                    ->default(fn (): ?string => CurrentOrganization::find()?->tax_exempt_note)
                    ->disabled(fn (?Invoice $record): bool => self::isIssued($record))
                    ->helperText(fn (?Invoice $record): string => self::isIssued($record)
                        ? "The VAT exempt note can't change once the invoice is issued."
                        : 'Printed under the totals, e.g. when no VAT applies.')
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled(trim((string) $state)) ? trim((string) $state) : null),

                Textarea::make('notes')
                    ->rows(4)
                    ->nullable()
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The exchange rate input shared by the form and the "Mark as Sent" modal: home-currency units per 1 unit of the invoice currency.
     *
     * @param  Closure(): string  $prefix
     */
    public static function exchangeRateField(Closure $prefix): TextInput
    {
        return TextInput::make('exchange_rate')
            ->label('Exchange rate')
            ->numeric()
            ->maxValue('9999999999')
            ->rules(['gt:0', 'decimal:0,8'])
            ->prefix($prefix)
            ->suffix(fn (): string => BillingDocumentFields::homeCurrencyCode())
            ->helperText('Frozen when the invoice is issued.')
            ->validationMessages([
                'required' => 'Enter the exchange rate to issue an invoice in another currency.',
                'numeric' => 'The exchange rate must be a number greater than 0.',
                'gt' => 'The exchange rate must be a number greater than 0.',
                'decimal' => 'The exchange rate can have at most 8 decimal places.',
                'max' => "The exchange rate can't be more than 9,999,999,999.",
            ]);
    }

    /**
     * Why the lines of the invoice can't change (the same two rules as `InvoiceLines::replace()`), or null when they
     * can. The stored status and payments decide, never the form state.
     */
    private static function linesLockReason(?Invoice $record): ?string
    {
        if (self::isIssued($record)) {
            return "The lines can't change once the invoice is issued.";
        }

        if (InvoiceLedger::cents($record?->amount_paid) > 0 || ($record?->payments()->exists() ?? false)) {
            return "The lines can't change once a payment is recorded.";
        }

        return null;
    }

    private static function issuesInvoice(mixed $status): bool
    {
        $status = $status instanceof InvoiceStatus ? $status : InvoiceStatus::tryFrom((string) (is_scalar($status) ? $status : ''));

        return in_array($status, [InvoiceStatus::Sent, InvoiceStatus::Paid, InvoiceStatus::Partial, InvoiceStatus::Overdue], true);
    }

    private static function isIssued(?Invoice $record): bool
    {
        return $record !== null && $record->status !== InvoiceStatus::Draft;
    }

    /**
     * The statuses a person can pick: Paid and Partial are set by the payments recorded, so they are only offered (and
     * the field locked) when the payments decide the status of the invoice. A person who may not change the status
     * (only the owner, admins and the invoice's creator may) is offered the stored status alone.
     *
     * @return array<string, string>
     */
    private static function statusOptions(?Invoice $record): array
    {
        if ($record !== null && ! self::canChangeStatus($record)) {
            return [$record->status->value => $record->status->getLabel()];
        }

        return collect(InvoiceStatus::cases())
            ->reject(fn (InvoiceStatus $status): bool => ! self::isSetByPayments($record) && in_array($status, [InvoiceStatus::Paid, InvoiceStatus::Partial], true))
            ->mapWithKeys(fn (InvoiceStatus $status): array => [$status->value => $status->getLabel()])
            ->all();
    }

    /**
     * Whether the signed-in user may change the status of the invoice (the `changeStatus` ability); always true on
     * create, where the status field is hidden and forced to Draft.
     */
    private static function canChangeStatus(?Invoice $record): bool
    {
        return $record === null || (Auth::user()?->can('changeStatus', $record) ?? false);
    }

    /**
     * Whether the payments recorded decide the status of the invoice: it is Paid or Partial, or it holds money (such as
     * a cancelled invoice not fully refunded), so a person can't move it to a status that contradicts its ledger.
     */
    private static function isSetByPayments(?Invoice $record): bool
    {
        return in_array($record?->status, [InvoiceStatus::Paid, InvoiceStatus::Partial], true)
            || InvoiceLedger::cents($record?->amount_paid) > 0;
    }
}
