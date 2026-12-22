<?php

namespace App\Filament\Support;

use App\Enums\Currency;
use App\Filament\Support\StateCasts\RecordKeyStateCast;
use App\Models\CatalogItem;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Services\Deals\DealCompany;
use App\Support\LineMath;
use App\Support\MoneyLimit;
use App\Support\NotificationText;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;

/**
 * The form fields an invoice, a quote and a recurring invoice template share: bill to (company, contact, deal),
 * default tax rate, lines with their live totals. The rules and the rounding of the lines are in
 * `App\Support\LineMath`; the writes are in `InvoiceLines`, the quote line writer and `RecurringInvoices`.
 */
final class BillingDocumentFields
{
    /** The payment terms an invoice or a recurring invoice can have: days before it is due, and their label. */
    public const PAYMENT_TERMS = [
        7 => 'Net 7',
        14 => 'Net 14',
        15 => 'Net 15',
        30 => 'Net 30',
        45 => 'Net 45',
        60 => 'Net 60',
        90 => 'Net 90',
        0 => 'Due on Receipt',
    ];

    private const QUANTITY_MESSAGE = 'Enter a quantity above 0 with at most 2 decimals.';

    public const UNIT_PRICE_MESSAGE = 'Enter a unit price of 0 or more with at most 2 decimals.';

    public const TAX_RATE_MESSAGE = 'Enter a tax rate from 0 to 100 with at most 2 decimals.';

    private const COMPANY_MESSAGE = 'Pick a company from the list.';

    private const BILLED_PARTY_MESSAGE = 'Pick a contact, or a company in "Bill to".';

    private const PAIR_MESSAGE = 'This contact isn\'t linked to the selected company. Pick one of its contacts or clear "Bill to".';

    /**
     * The "Bill to" company select.
     *
     * @param  Closure(Invoice|Quote|RecurringInvoice|null): bool  $isLocked
     */
    public static function companySelect(Closure $isLocked, string $lockedHelperText): Select
    {
        return RecordKeyField::select('company_id')
            ->label('Bill to')
            ->relationship(
                'company',
                'name',
                fn (Builder $query, Invoice|Quote|RecurringInvoice|null $record): Builder => $query
                    ->where('companies.organization_id', CurrentOrganization::find()?->id)
                    ->where(fn (Builder $query): Builder => $query
                        ->whereNull('companies.deleted_at')
                        ->when($record?->company_id, fn (Builder $query, int $companyId): Builder => $query->orWhere('companies.id', $companyId)))
            )
            ->getOptionLabelFromRecordUsing(fn (Company $company): string => $company->name.($company->trashed() ? ' (deleted)' : ''))
            ->placeholder('No company')
            ->nullable()
            ->searchable()
            ->preload()
            ->live()
            ->disabled(fn (Invoice|Quote|RecurringInvoice|null $record): bool => $isLocked($record))
            ->helperText(fn (Invoice|Quote|RecurringInvoice|null $record): ?string => $isLocked($record)
                ? $lockedHelperText
                : null)
            ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                $companyId = RecordKeyStateCast::toKey($state);
                $contactId = RecordKeyStateCast::toKey($get('contact_id'));

                if ($companyId === null || $contactId === null) {
                    return;
                }

                if (! self::contactIsLinkedToCompany($contactId, $companyId)) {
                    $set('contact_id', null);
                    $set('deal_id', null);
                }
            })
            ->rules([
                fn (Invoice|Quote|RecurringInvoice|null $record) => Rule::exists(Company::class, 'id')->where(
                    fn ($query) => $query
                        ->where('organization_id', CurrentOrganization::find()?->id)
                        ->where(fn ($query) => $query
                            ->whereNull('deleted_at')
                            ->when($record?->company_id, fn ($query, int $companyId) => $query->orWhere('id', $companyId)))
                ),
            ])
            ->validationMessages(['exists' => self::COMPANY_MESSAGE, 'in' => self::COMPANY_MESSAGE]);
    }

    /**
     * The contact select, with the company/contact pair rule.
     *
     * @param  Closure(Invoice|Quote|RecurringInvoice|null): bool  $isLocked
     */
    public static function contactSelect(Closure $isLocked): Select
    {
        return RecordKeyField::select('contact_id')
            ->label('Contact')
            ->relationship(
                'contact',
                'name',
                fn (Builder $query, Invoice|Quote|RecurringInvoice|null $record, Get $get): Builder => $query
                    ->where('organization_id', CurrentOrganization::find()?->id)
                    ->where(fn (Builder $query): Builder => $query
                        ->where(fn (Builder $query): Builder => $query
                            ->whereNull('contacts.deleted_at')
                            ->when(self::companyIdForContacts($get, $record, $isLocked), fn (Builder $query, int $companyId): Builder => $query
                                ->whereIn('contacts.id', DB::table('company_contact')->where('company_id', $companyId)->select('contact_id'))))
                        ->when($record?->contact_id, fn (Builder $query, int $contactId): Builder => $query->orWhere('contacts.id', $contactId)))
            )
            ->getOptionLabelFromRecordUsing(fn (Contact $contact): string => $contact->name.($contact->trashed() ? ' (deleted)' : ''))
            ->required(fn (Get $get, Invoice|Quote|RecurringInvoice|null $record): bool => self::companyIdForContacts($get, $record, $isLocked) === null)
            ->searchable()
            ->preload()
            ->live()
            ->helperText(fn (Get $get): ?string => filled($get('company_id'))
                ? 'Only the contacts of the selected company are listed.'
                : null)
            ->afterStateUpdated(function (mixed $state, Set $set, Get $get): void {
                $set('deal_id', null);

                if (blank($get('company_id'))) {
                    $set('company_id', self::defaultCompanyId(RecordKeyStateCast::toKey($state)));
                }
            })
            ->rules([
                fn (Invoice|Quote|RecurringInvoice|null $record) => Rule::exists(Contact::class, 'id')->where(
                    fn ($query) => $query
                        ->where('organization_id', CurrentOrganization::find()?->id)
                        ->where(fn ($query) => $query
                            ->whereNull('deleted_at')
                            ->when($record?->contact_id, fn ($query, int $contactId) => $query->orWhere('id', $contactId)))
                ),
                fn (Get $get, Invoice|Quote|RecurringInvoice|null $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record, $isLocked): void {
                    $message = self::pairRefusal($get, $record, $value, $isLocked);

                    if ($message !== null) {
                        $fail($message);
                    }
                },
            ])
            ->validationMessages([
                'required' => self::BILLED_PARTY_MESSAGE,
                'in' => fn (Get $get, Invoice|Quote|RecurringInvoice|null $record): ?string => self::pairRefusal($get, $record, $get('contact_id'), $isLocked),
            ]);
    }

    /**
     * The deal select: lists the deals of the picked contact and fills the first blank line.
     */
    public static function dealSelect(): Select
    {
        return RecordKeyField::select('deal_id')
            ->label('Deal')
            ->nullable()
            ->searchable()
            ->live()
            ->options(function (Get $get): array {
                $contactId = $get('contact_id');
                $currency = CurrentOrganization::find()?->currencyCode() ?? 'USD';

                if (! $contactId) {
                    return [];
                }

                return Deal::query()
                    ->where('contact_id', $contactId)
                    ->orderByDesc('created_at')
                    ->get()
                    ->mapWithKeys(fn (Deal $deal): array => [
                        $deal->id => $deal->value
                            ? "{$deal->title} — ".number_format((float) $deal->value, 2)." {$currency}"
                            : $deal->title,
                    ])
                    ->all();
            })
            ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                if (! $state) {
                    return;
                }

                $deal = Deal::find($state);

                if (! $deal) {
                    return;
                }

                if (blank($get('company_id'))) {
                    $set('company_id', self::defaultCompanyId(RecordKeyStateCast::toKey($get('contact_id')), $deal));
                }

                if (self::currencyCode($get('currency')) !== self::homeCurrencyCode()) {
                    return;
                }

                self::fillFirstEmptyLineFromDeal($deal, $get, $set);
            })
            ->helperText(fn (Get $get): ?string => $get('contact_id')
                ? null
                : 'Select a contact first');
    }

    /**
     * @param  Closure(Invoice|Quote|RecurringInvoice|null): ?string  $linesLockReason
     */
    public static function defaultTaxRateInput(Closure $linesLockReason): TextInput
    {
        return TextInput::make('default_tax_rate')
            ->label('Default tax rate')
            ->numeric()
            ->required()
            ->minValue(0)
            ->maxValue(100)
            ->rules(['decimal:0,2'])
            ->suffix('%')
            ->default(fn (): string => (string) (CurrentOrganization::find()?->default_tax_rate ?? '0'))
            ->live(onBlur: true)
            ->afterStateUpdated(fn (TextInput $component, mixed $old, Get $get, Set $set) => self::moveLinesToDefaultRate($component->getRawState(), $old, $get, $set))
            ->disabled(fn (Invoice|Quote|RecurringInvoice|null $record): bool => $linesLockReason($record) !== null)
            ->helperText(fn (Invoice|Quote|RecurringInvoice|null $record): string => $linesLockReason($record) ?? 'New lines start with this rate. Lines still at the previous default follow it.')
            ->validationMessages([
                'required' => self::TAX_RATE_MESSAGE,
                'numeric' => self::TAX_RATE_MESSAGE,
                'min' => self::TAX_RATE_MESSAGE,
                'max' => self::TAX_RATE_MESSAGE,
                'decimal' => self::TAX_RATE_MESSAGE,
            ]);
    }

    /**
     * The lines repeater with its validation messages and live line totals.
     *
     * @param  'invoice'|'quote'  $document
     * @param  Closure(Invoice|Quote|RecurringInvoice|null): ?string  $linesLockReason
     */
    public static function linesRepeater(string $document, Closure $linesLockReason): Repeater
    {
        $article = match ($document) {
            'invoice' => 'An invoice',
            'quote' => 'A quote',
        };

        return Repeater::make('lines')
            ->label('Lines')
            ->table([
                TableColumn::make('Catalog'),
                TableColumn::make('Description'),
                TableColumn::make('Quantity'),
                TableColumn::make('Unit price'),
                TableColumn::make('Tax rate'),
                TableColumn::make('Total'),
            ])
            ->schema([
                RecordKeyField::select('catalog_item_id')
                    ->hiddenLabel()
                    ->placeholder('Pick from catalog')
                    ->options(fn (): array => self::catalogItemOptions())
                    ->searchable()
                    ->live()
                    ->dehydrated(false)
                    ->validatedWhenNotDehydrated(false)
                    ->afterStateUpdated(fn (mixed $state, Get $get, Set $set) => self::fillLineFromCatalogItem($document, $state, $get, $set)),
                TextInput::make('description')
                    ->hiddenLabel()
                    ->required()
                    ->maxLength(255)
                    ->validationMessages([
                        'required' => 'Enter a description.',
                        'max' => "The description can't be longer than 255 characters.",
                    ]),
                TextInput::make('quantity')
                    ->hiddenLabel()
                    ->numeric()
                    ->required()
                    ->default('1')
                    ->rules(['gt:0', 'decimal:0,2'])
                    ->maxValue('99999999.99')
                    ->live(onBlur: true)
                    ->validationMessages([
                        'required' => self::QUANTITY_MESSAGE,
                        'numeric' => self::QUANTITY_MESSAGE,
                        'gt' => self::QUANTITY_MESSAGE,
                        'decimal' => self::QUANTITY_MESSAGE,
                        'max' => self::QUANTITY_MESSAGE,
                    ]),
                TextInput::make('unit_price')
                    ->hiddenLabel()
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->maxValue(MoneyLimit::MAX)
                    ->rules(['decimal:0,2'])
                    ->prefix(fn (Get $get): string => self::currencyCode($get('../../currency')))
                    ->live(onBlur: true)
                    ->validationMessages([
                        'required' => self::UNIT_PRICE_MESSAGE,
                        'numeric' => self::UNIT_PRICE_MESSAGE,
                        'min' => self::UNIT_PRICE_MESSAGE,
                        'decimal' => self::UNIT_PRICE_MESSAGE,
                        'max' => "The unit price can't be more than 99,999,999.99.",
                    ]),
                TextInput::make('tax_rate')
                    ->hiddenLabel()
                    ->numeric()
                    ->nullable()
                    ->default(fn (Get $get): string => self::lineDefaultRate($get('../../default_tax_rate')))
                    ->minValue(0)
                    ->maxValue(100)
                    ->rules(['decimal:0,2'])
                    ->suffix('%')
                    ->live(onBlur: true)
                    ->validationMessages([
                        'numeric' => self::TAX_RATE_MESSAGE,
                        'min' => self::TAX_RATE_MESSAGE,
                        'max' => self::TAX_RATE_MESSAGE,
                        'decimal' => self::TAX_RATE_MESSAGE,
                    ]),
                TextEntry::make('line_total')
                    ->hiddenLabel()
                    ->state(fn (Get $get): string => ($cents = LineMath::previewLineCents(self::numberAsString($get('quantity')), self::numberAsString($get('unit_price')))) === null
                        ? '—'
                        : number_format($cents / 100, 2)),
            ])
            ->defaultItems(1)
            ->minItems(1)
            ->maxItems(LineMath::MAX_LINES)
            ->validationMessages([
                'min' => "{$article} needs at least one line.",
                'max' => $article.' can have at most '.LineMath::MAX_LINES.' lines.',
            ])
            ->addActionLabel('Add line')
            ->reorderable()
            ->reorderableWithDragAndDrop()
            ->reorderableWithButtons(false)
            ->disabled(fn (Invoice|Quote|RecurringInvoice|null $record): bool => $linesLockReason($record) !== null)
            ->helperText(fn (Invoice|Quote|RecurringInvoice|null $record, Get $get): ?string => $linesLockReason($record) ?? self::catalogCurrencyHint($document, $get))
            ->columnSpanFull();
    }

    /**
     * The organization's active catalog items by name, labelled with their price in the home currency.
     *
     * @return array<int, string>
     */
    public static function catalogItemOptions(): array
    {
        return CatalogItem::query()
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (CatalogItem $item): array => [
                $item->id => $item->name.' — '.Number::currency((float) $item->unit_price, self::homeCurrencyCode(), precision: 2),
            ])
            ->all();
    }

    /**
     * A pick copies the item's description, unit price and tax rate into the line (the line keeps a copy, never a link)
     * and sends the select back to its placeholder. An unknown, archived or foreign item fills nothing. In a document
     * currency other than the home currency the number is copied as is and the user is told to check it.
     *
     * @param  'invoice'|'quote'  $document
     */
    private static function fillLineFromCatalogItem(string $document, mixed $state, Get $get, Set $set): void
    {
        $key = RecordKeyStateCast::toKey($state);

        if ($key === null) {
            return;
        }

        $item = CatalogItem::query()->find($key);

        if ($item === null) {
            Notification::make()
                ->danger()
                ->title('Item not found')
                ->body('This item is no longer in the catalog. Pick another one or type the line.')
                ->send();
            $set('catalog_item_id', null);

            return;
        }

        $set('description', $item->lineDescription());
        $set('unit_price', $item->unit_price);
        $set('tax_rate', $item->tax_rate ?? self::lineDefaultRate($get('../../default_tax_rate')));

        if (blank($get('quantity'))) {
            $set('quantity', '1');
        }

        $home = self::homeCurrencyCode();
        $documentCurrency = self::currencyCode($get('../../currency'));

        if ($documentCurrency !== $home) {
            $price = number_format((float) $item->unit_price, 2);

            Notification::make()
                ->warning()
                ->title('Check the unit price')
                ->body(NotificationText::plain("\"{$item->name}\" costs {$price} {$home} in the catalog. The number was copied as is to this {$documentCurrency} {$document}: change it if needed."))
                ->send();
        }

        $set('catalog_item_id', null);
    }

    /**
     * The standing hint under the lines when the document is not in the home currency and the catalog has items.
     *
     * @param  'invoice'|'quote'  $document
     */
    private static function catalogCurrencyHint(string $document, Get $get): ?string
    {
        $home = self::homeCurrencyCode();
        $documentCurrency = self::currencyCode($get('currency'));

        if ($documentCurrency === $home || ! CatalogItem::query()->exists()) {
            return null;
        }

        return "Catalog prices are in {$home}. A price picked from the catalog is copied as is: check it for this {$documentCurrency} {$document}.";
    }

    /**
     * The Subtotal, Tax and Total entries under the lines.
     *
     * @param  Closure(Invoice|Quote|RecurringInvoice|null): ?string  $linesLockReason
     * @return list<TextEntry>
     */
    public static function totalsEntries(Closure $linesLockReason): array
    {
        return [
            TextEntry::make('lines_subtotal')
                ->label('Subtotal')
                ->state(fn (Get $get, Invoice|Quote|RecurringInvoice|null $record): string => self::totalsLine('subtotal', $get, $record, $linesLockReason)),

            TextEntry::make('lines_tax')
                ->label('Tax')
                ->state(fn (Get $get, Invoice|Quote|RecurringInvoice|null $record): string => self::totalsLine('tax', $get, $record, $linesLockReason)),

            TextEntry::make('lines_total')
                ->label('Total')
                ->state(fn (Get $get, Invoice|Quote|RecurringInvoice|null $record): string => self::totalsLine('total', $get, $record, $linesLockReason)),
        ];
    }

    /**
     * The lines of the form as the service expects them: only the keys description, quantity, unit_price and tax_rate
     * are kept (browser state is forged input, so no other key such as a line tax reaches the service), the values as
     * received, except that a number becomes a string (a numeric text input hands its state over as an int or a float,
     * `NumberStateCast`; the shortest string of a validated value is exact). Anything that is not a list of lines gives no lines.
     *
     * @return list<mixed>
     */
    public static function linesForService(mixed $lines): array
    {
        if (! is_array($lines)) {
            return [];
        }

        return array_values(array_map(function (mixed $line): mixed {
            if (! is_array($line)) {
                return $line;
            }

            $line = array_intersect_key($line, array_flip(['description', 'quantity', 'unit_price', 'tax_rate']));

            foreach (['quantity', 'unit_price', 'tax_rate'] as $key) {
                if (array_key_exists($key, $line)) {
                    $line[$key] = self::numberAsString($line[$key]);
                }
            }

            return $line;
        }, $lines));
    }

    /**
     * A numeric text input hands its state over as an int or a float (`NumberStateCast`); the shortest string of a
     * validated value is exact. Any other value is returned unchanged.
     */
    private static function numberAsString(mixed $value): mixed
    {
        return is_int($value) || is_float($value) ? (string) $value : $value;
    }

    /**
     * The currency code of the current organization (USD when it has none).
     */
    public static function homeCurrencyCode(): string
    {
        return CurrentOrganization::find()?->currencyCode() ?? 'USD';
    }

    /**
     * TND, EUR and USD, the home currency when it is none of them, and the record's own currency when still missing.
     *
     * @return array<string, string>
     */
    public static function currencyOptions(Invoice|Quote|RecurringInvoice|null $record): array
    {
        return collect([Currency::Tnd, Currency::Eur, Currency::Usd, Currency::tryFrom(self::homeCurrencyCode()), $record?->currency])
            ->filter()
            ->unique(fn (Currency $currency): string => $currency->value)
            ->mapWithKeys(fn (Currency $currency): array => [$currency->value => $currency->getLabel()])
            ->all();
    }

    /**
     * One money entry of the totals under the lines: the stored value when the lines of an invoice or a quote are locked
     * (issued or paid), otherwise the preview of the lines typed so far (a template stores no totals).
     *
     * @param  'subtotal'|'tax'|'total'  $part
     * @param  Closure(Invoice|Quote|RecurringInvoice|null): ?string  $linesLockReason
     */
    private static function totalsLine(string $part, Get $get, Invoice|Quote|RecurringInvoice|null $record, Closure $linesLockReason): string
    {
        if (($record instanceof Invoice || $record instanceof Quote) && $linesLockReason($record) !== null) {
            return (string) Number::currency((float) match ($part) {
                'subtotal' => $record->subtotal(),
                'tax' => $record->tax_total,
                default => $record->amount,
            }, $record->currency->value, precision: 2);
        }

        $totals = LineMath::previewTotals(self::linesForService($get('lines')));

        return Number::currency($totals[$part] / 100, self::currencyCode($get('currency')), precision: 2);
    }

    public static function currencyCode(mixed $state): string
    {
        if ($state instanceof Currency) {
            return $state->value;
        }

        if (is_string($state) && Currency::tryFrom($state) !== null) {
            return $state;
        }

        return self::homeCurrencyCode();
    }

    /**
     * Picking a deal in the home currency fills the first line with the deal title and value, only while that line is
     * still blank; a typed line is never overwritten.
     */
    private static function fillFirstEmptyLineFromDeal(Deal $deal, Get $get, Set $set): void
    {
        $lines = (array) $get('lines');
        $key = array_key_first($lines);

        if ($key === null || ! is_array($lines[$key])) {
            return;
        }

        if (filled($lines[$key]['description'] ?? null) || filled($lines[$key]['unit_price'] ?? null)) {
            return;
        }

        $set("lines.{$key}.description", $deal->title);

        if ($deal->value) {
            $set("lines.{$key}.unit_price", $deal->value);
        }
    }

    private static function isValidRate(mixed $value): bool
    {
        $value = self::numberAsString($value);

        return is_string($value) && preg_match('/^\d{1,3}(?:\.\d{1,2})?\z/', $value) === 1 && (float) $value <= 100;
    }

    /**
     * The rate a new line starts at: the document's default when it is a valid rate, otherwise the organization's.
     */
    private static function lineDefaultRate(mixed $documentDefault): string
    {
        if (self::isValidRate($documentDefault)) {
            return (string) self::numberAsString($documentDefault);
        }

        return (string) (CurrentOrganization::find()?->default_tax_rate ?? '0');
    }

    /**
     * Whether two rate states are the same rate (blank, null or missing count as 0; a non-scalar is never the same).
     */
    private static function isSameRate(mixed $first, mixed $second): bool
    {
        $first = $first === null || $first === '' ? 0 : $first;
        $second = $second === null || $second === '' ? 0 : $second;

        if (! is_numeric($first) || ! is_numeric($second)) {
            return false;
        }

        return (int) round((float) $first * 100) === (int) round((float) $second * 100);
    }

    /**
     * The company to bill by default: the deal's live company when the contact is linked to it, else the only live
     * company of the contact; null when there is none, several, or no contact.
     */
    public static function defaultCompanyId(?int $contactId, ?Deal $deal = null): ?int
    {
        if ($contactId === null) {
            return null;
        }

        $dealCompanyId = $deal?->company?->id;

        if ($dealCompanyId !== null && self::contactIsLinkedToCompany($contactId, $dealCompanyId)) {
            return $dealCompanyId;
        }

        return DealCompany::defaultIdFor($contactId);
    }

    /**
     * The company the contact list and the pair rule use: the stored company once the bill-to is locked (the field is
     * locked and the browser's value is ignored), else the one picked in the form.
     *
     * @param  Closure(Invoice|Quote|RecurringInvoice|null): bool  $isLocked
     */
    private static function companyIdForContacts(Get $get, Invoice|Quote|RecurringInvoice|null $record, Closure $isLocked): ?int
    {
        return $isLocked($record) ? $record->company_id : RecordKeyStateCast::toKey($get('company_id'));
    }

    /**
     * The refusal of a contact that is not linked to the company the document is billed to, null when the pair is fine
     * (no company, no readable contact, the pair already stored on the record, or a linked contact).
     *
     * @param  Closure(Invoice|Quote|RecurringInvoice|null): bool  $isLocked
     */
    private static function pairRefusal(Get $get, Invoice|Quote|RecurringInvoice|null $record, mixed $value, Closure $isLocked): ?string
    {
        $companyId = self::companyIdForContacts($get, $record, $isLocked);
        $contactId = RecordKeyStateCast::toKey($value);

        if ($companyId === null || $contactId === null) {
            return null;
        }

        if ($record !== null && $record->company_id === $companyId && $record->contact_id === $contactId) {
            return null;
        }

        return self::contactIsLinkedToCompany($contactId, $companyId) ? null : self::PAIR_MESSAGE;
    }

    private static function contactIsLinkedToCompany(int $contactId, int $companyId): bool
    {
        return DB::table('company_contact')->where('company_id', $companyId)->where('contact_id', $contactId)->exists();
    }

    /**
     * Changing the document's default moves the lines that were still at the previous default to the new one; lines at
     * another rate are kept. The new default is the raw text of the field (the cast state turns `abc` into 0 and `1e1`
     * into 10); an invalid one, an array included, moves nothing.
     */
    private static function moveLinesToDefaultRate(mixed $state, mixed $old, Get $get, Set $set): void
    {
        if (! self::isValidRate($state)) {
            return;
        }

        foreach ((array) $get('lines') as $key => $line) {
            if (is_array($line) && self::isSameRate($line['tax_rate'] ?? null, $old)) {
                $set("lines.{$key}.tax_rate", self::numberAsString($state));
            }
        }
    }
}
