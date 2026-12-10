<?php

namespace App\Models;

use App\Enums\Currency;
use App\Enums\QuoteStatus;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\LineMath;
use Database\Factories\QuoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Number;

/**
 * An offer to a contact or a company, with its own lines and its own `Q-` numbers. A quote is not part of the invoice
 * ledger: no invoice query, report or export reads it. The totals and the conversion columns are written by services
 * only, so they are not mass assignable.
 */
class Quote extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<QuoteFactory> */
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'contact_id',
        'company_id',
        'deal_id',
        'quote_number',
        'status',
        'currency',
        'default_tax_rate',
        'tax_exempt_note',
        'issued_at',
        'valid_until',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'default_tax_rate' => 'decimal:2',
            'currency' => Currency::class,
            'status' => QuoteStatus::class,
            'issued_at' => 'date',
            'valid_until' => 'date',
            'converted_at' => 'datetime',
        ];
    }

    /**
     * The contact the quote is for, including a contact that was deleted since.
     *
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }

    /**
     * The company the quote is for, including a company deleted since.
     *
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Deal, $this>
     */
    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    /**
     * The user who created the quote (null when that user was deleted).
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The invoice this quote was converted to (null before the conversion, or when that invoice was deleted since).
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function convertedInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'converted_invoice_id');
    }

    /**
     * The sent-mail ledger rows of the quote (FEAT-231), read through the organization scope.
     *
     * @return HasMany<OutboundEmail, $this>
     */
    public function outboundEmails(): HasMany
    {
        return $this->hasMany(OutboundEmail::class);
    }

    /**
     * @return HasMany<QuoteLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(QuoteLine::class)->orderBy('position');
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
        return LineMath::taxBreakdown($this->lines);
    }

    /**
     * An amount of this quote in its own currency, always with 2 decimals.
     */
    public function formatMoney(float|int|string|null $amount): string
    {
        return (string) Number::currency((float) $amount, $this->currency->value, precision: 2);
    }

    /**
     * The filled lines of the billed company's current address, in print order: street, "zip city", country. A quote
     * keeps no copy of the address, so every status reads the live one. Empty without a company.
     *
     * @return list<string>
     */
    public function billingAddressLines(): array
    {
        if ($this->company_id === null) {
            return [];
        }

        $address = $this->company?->address;

        return array_values(array_filter([
            filled($address?->street) ? $address->street : null,
            trim(($address?->zip ?? '').' '.($address?->city ?? '')),
            filled($address?->country) ? $address->country : null,
        ], fn (?string $line): bool => filled($line)));
    }

    /**
     * Whether the quote was converted to an invoice (stays true when that invoice is deleted later).
     */
    public function isConverted(): bool
    {
        return $this->converted_at !== null;
    }
}
