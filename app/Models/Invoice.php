<?php

namespace App\Models;

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Concerns\BelongsToOrganization;
use App\Observers\InvoiceObserver;
use App\Support\LineMath;
use App\Support\LocalTime;
use App\Support\Reports\HomeAmount;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

#[ObservedBy([InvoiceObserver::class])]
class Invoice extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<InvoiceFactory> */
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'contact_id',
        'company_id',
        'deal_id',
        'invoice_number',
        'amount',
        'amount_paid',
        'currency',
        'exchange_rate',
        'payment_terms',
        'status',
        'issued_at',
        'due_at',
        'paid_at',
        'notes',
        'tax_exempt_note',
        'default_tax_rate',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'default_tax_rate' => 'decimal:2',
            'currency' => Currency::class,
            'exchange_rate' => 'decimal:8',
            'payment_terms' => 'integer',
            'status' => InvoiceStatus::class,
            'issued_at' => 'date',
            'due_at' => 'date',
            'paid_at' => 'date',
            'recurring_period' => 'date',
            'recurring_late' => 'boolean',
        ];
    }

    /**
     * The contact the invoice was billed to, including a contact that was deleted since, so the invoice still shows who it was for.
     *
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }

    /**
     * The company the invoice is billed to, including a company deleted since, so the invoice still shows who it was for.
     *
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /**
     * The filled lines of the billed company's address, in print order: street, "zip city", country. A Draft reads the company's current address, any other status the copy made when the invoice left Draft. Empty without a company.
     *
     * @return list<string>
     */
    public function billingAddressLines(): array
    {
        if ($this->company_id === null) {
            return [];
        }

        if (($this->status ?? InvoiceStatus::Draft) === InvoiceStatus::Draft) {
            $address = $this->company?->address;
            $street = $address?->street;
            $zip = $address?->zip;
            $city = $address?->city;
            $country = $address?->country;
        } else {
            $street = $this->billing_street;
            $zip = $this->billing_zip;
            $city = $this->billing_city;
            $country = $this->billing_country;
        }

        return array_values(array_filter([
            filled($street) ? $street : null,
            trim(($zip ?? '').' '.($city ?? '')),
            filled($country) ? $country : null,
        ], fn (?string $line): bool => filled($line)));
    }

    /**
     * The name of the company billed for screens, followed by " (deleted)" when the company was deleted (null without a company).
     */
    public function companyLabel(): ?string
    {
        $company = $this->company;

        if ($company === null) {
            return null;
        }

        return $company->name.($company->trashed() ? ' (deleted)' : '');
    }

    /**
     * The contact's name for screens, followed by " (deleted)" when the contact was deleted (null without a contact).
     * A name copied when the contact's personal data was erased is shown instead of the contact's current one.
     */
    public function contactLabel(): ?string
    {
        $contact = $this->contact;

        if ($contact === null) {
            return null;
        }

        return ($this->billing_contact_name ?? $contact->name).($contact->trashed() ? ' (deleted)' : '');
    }

    /**
     * Who the invoice is addressed to: the name, email and phone copied onto the invoice when the contact's personal data
     * was erased, else the contact's current ones (null without a contact).
     *
     * @return array{name: string, email: ?string, phone: ?string}|null
     */
    public function billToContact(): ?array
    {
        if ($this->billing_contact_name !== null) {
            return [
                'name' => $this->billing_contact_name,
                'email' => $this->billing_contact_email,
                'phone' => $this->billing_contact_phone,
            ];
        }

        $contact = $this->contact;

        if ($contact === null) {
            return null;
        }

        return ['name' => $contact->name, 'email' => $contact->email, 'phone' => $contact->phone];
    }

    /**
     * The recurring invoice template this invoice was made from (null for a normal invoice, or when the template was
     * deleted since). `recurring_invoice_id`, `recurring_period` and `recurring_late` are written only by the generator
     * and by `App\Services\Invoices\RecurringInvoices`, which links the invoice a template is copied from (`recurring_late`
     * is true when the generator made the invoice after its date).
     *
     * @return BelongsTo<RecurringInvoice, $this>
     */
    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoice::class);
    }

    /**
     * The user who created the invoice (null for older rows or when that user was deleted).
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<Deal, $this>
     */
    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    /**
     * The payment ledger of the invoice (callers order it).
     *
     * @return HasMany<InvoicePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class);
    }

    /**
     * The sent-mail ledger rows of the invoice (FEAT-188), read through the organization scope.
     *
     * @return HasMany<OutboundEmail, $this>
     */
    public function outboundEmails(): HasMany
    {
        return $this->hasMany(OutboundEmail::class);
    }

    /**
     * The lines of the invoice in their order (only `App\Services\Invoices\InvoiceLines` writes them).
     *
     * @return HasMany<InvoiceLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('position');
    }

    /**
     * The lines to show for the invoice: the stored ones, or, for an invoice made before lines existed, one line built
     * from its deal title (or "Invoice N") and its amount (the rule of the edit form and of the backfill). Never save
     * the synthetic line: lines are only written by `InvoiceLines` (`replace()`, and `storeSingleLine()` for the
     * backfill).
     *
     * @return Collection<int, InvoiceLine>
     */
    public function displayLines(): Collection
    {
        if ($this->lines->isNotEmpty()) {
            return $this->lines;
        }

        return new Collection([new InvoiceLine([
            'position' => 1,
            'description' => $this->deal?->title ?? "Invoice {$this->invoice_number}",
            'quantity' => '1.00',
            'unit_price' => $this->amount,
            'line_total' => $this->amount,
            'tax_rate' => '0.00',
            'line_tax' => '0.00',
        ])]);
    }

    /**
     * The net amount before tax: `amount` minus `tax_total`, computed in integer cents.
     */
    public function subtotal(): string
    {
        $cents = (int) round((float) $this->amount * 100) - (int) round((float) $this->tax_total * 100);

        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * One row per tax rate above 0, from the stored line taxes; empty when no line is taxed.
     *
     * @return list<array{rate: string, tax: string}>
     */
    public function taxBreakdown(): array
    {
        return LineMath::taxBreakdown($this->displayLines());
    }

    public function scopePaid(Builder $query): Builder
    {
        return $query
            ->where('status', InvoiceStatus::Paid->value)
            ->whereNotNull('paid_at');
    }

    /**
     * Adds `home_amount`: the amount in the home currency at the invoice's frozen rate, rounded to cents like every home
     * total; NULL when the rate is unknown.
     */
    public function scopeWithHomeAmount(Builder $query, string $homeCurrency): Builder
    {
        return $query
            ->select('invoices.*')
            ->selectRaw(HomeAmount::sql('invoices.amount').' AS home_amount', [$homeCurrency]);
    }

    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereIn('status', [
            InvoiceStatus::Sent->value,
            InvoiceStatus::Partial->value,
            InvoiceStatus::Overdue->value,
        ]);
    }

    public function scopeOverdue(Builder $query): Builder
    {
        return $query->where(function (Builder $builder): void {
            $builder
                ->where('status', InvoiceStatus::Overdue->value)
                ->orWhere(function (Builder $innerBuilder): void {
                    $innerBuilder
                        ->whereIn('status', [InvoiceStatus::Sent->value, InvoiceStatus::Partial->value])
                        ->where('due_at', '<', LocalTime::todayDate());
                });
        });
    }

    /**
     * An amount of this invoice in its own currency, always with 2 decimals.
     */
    public function formatMoney(float|int|string|null $amount): string
    {
        return (string) Number::currency((float) $amount, $this->currency->value, precision: 2);
    }

    /**
     * An exchange rate without its trailing decimal zeros (`3.40000000` becomes `3.4`, `10.00000000` becomes `10`).
     */
    public static function trimExchangeRate(?string $rate): ?string
    {
        if ($rate === null || ! str_contains($rate, '.')) {
            return $rate;
        }

        return rtrim(rtrim($rate, '0'), '.');
    }

    /**
     * The rate of the most recently issued invoice of the current organization in that currency, trimmed, or null.
     */
    public static function latestExchangeRate(Currency $currency): ?string
    {
        $rate = self::query()
            ->where('currency', $currency->value)
            ->where('status', '!=', InvoiceStatus::Draft->value)
            ->whereNotNull('exchange_rate')
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->value('exchange_rate');

        return self::trimExchangeRate($rate === null ? null : (string) $rate);
    }

    /**
     * An unpaid invoice whose due date is strictly before today in the organization timezone (an invoice due today is
     * not past due yet).
     */
    public function isPastDue(): bool
    {
        return in_array($this->status, [InvoiceStatus::Sent, InvoiceStatus::Partial, InvoiceStatus::Overdue], true)
            && $this->due_at !== null
            && $this->due_at->toDateString() < LocalTime::todayDate();
    }

    public function scopeThisMonth(Builder $query): Builder
    {
        return $query->whereBetween('issued_at', LocalTime::periodDates('month'));
    }
}
