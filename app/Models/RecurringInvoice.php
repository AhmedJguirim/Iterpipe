<?php

namespace App\Models;

use App\Enums\Currency;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\LineMath;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\RecurringInvoiceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A monthly invoice template. It is not an invoice: it never counts in money owed, revenue, reports or numbering.
 *
 * Columns: `day_of_month` is the wanted day (1 to 31); `starts_on` means no invoice is dated before it; `ends_on` means
 * no invoice is dated after it (null = no end); `max_invoices` stops the template after that many invoices (null = no
 * limit); `invoices_created` is how many were made, still counted when a draft is deleted later; `next_issue_on` is the
 * date of the next invoice to make (the generator moves it forward, so a deleted draft is never made again);
 * `paused_at` means paused while it is set.
 *
 * `next_issue_on`, `invoices_created` and `paused_at` are written by the server only, so they are not mass assignable.
 */
class RecurringInvoice extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<RecurringInvoiceFactory> */
    use HasFactory;

    /** Every template of the organization counts, paused and finished ones too. */
    public const MAX_PER_ORGANIZATION = 100;

    protected $fillable = [
        'organization_id',
        'contact_id',
        'company_id',
        'deal_id',
        'currency',
        'payment_terms',
        'default_tax_rate',
        'tax_exempt_note',
        'notes',
        'day_of_month',
        'starts_on',
        'ends_on',
        'max_invoices',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'currency' => Currency::class,
            'default_tax_rate' => 'decimal:2',
            'payment_terms' => 'integer',
            'day_of_month' => 'integer',
            'max_invoices' => 'integer',
            'invoices_created' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'next_issue_on' => 'date',
            'paused_at' => 'datetime',
        ];
    }

    /**
     * The date of this template's invoice in the month of `$month`: the wanted day, or the last day of a shorter month.
     */
    public function issueDateIn(CarbonInterface $month): CarbonImmutable
    {
        $first = CarbonImmutable::instance($month)->startOfMonth();

        return $first->setDay(min($this->day_of_month, $first->daysInMonth));
    }

    /**
     * The first invoice date of this template on or after the date `$from`: the one of that month, or of the next month
     * when that day is already past.
     */
    public function firstIssueDateFrom(CarbonInterface $from): CarbonImmutable
    {
        $date = $this->issueDateIn($from);

        if ($date->toDateString() >= $from->toDateString()) {
            return $date;
        }

        return $this->issueDateIn(CarbonImmutable::instance($from)->startOfMonth()->addMonth());
    }

    /**
     * Whether no invoice is left to make: the maximum is reached, or the next date is after the end date.
     */
    public function isFinished(): bool
    {
        if ($this->max_invoices !== null && $this->invoices_created >= $this->max_invoices) {
            return true;
        }

        return $this->ends_on !== null && $this->next_issue_on->toDateString() > $this->ends_on->toDateString();
    }

    /**
     * What one invoice of this template totals, tax included, in cents.
     */
    public function totalCents(): int
    {
        return $this->totals()['total'];
    }

    /**
     * The subtotal, tax and total of one invoice of this template, in cents.
     *
     * @return array{subtotal: int, tax: int, total: int}
     */
    public function totals(): array
    {
        return LineMath::previewTotals($this->lines->map(fn (RecurringInvoiceLine $line): array => [
            'quantity' => (string) $line->quantity,
            'unit_price' => (string) $line->unit_price,
            'tax_rate' => (string) $line->tax_rate,
        ])->all());
    }

    /**
     * The templates with an invoice to make on `$today` (a `Y-m-d` date in the organization's timezone): not paused,
     * the next date reached and not after the end date, and fewer invoices made than the maximum.
     *
     * @param  Builder<static>  $query
     */
    public function scopeDue(Builder $query, string $today): void
    {
        $query
            ->whereNull('paused_at')
            ->where('next_issue_on', '<=', $today)
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereColumn('next_issue_on', '<=', 'ends_on'))
            ->where(fn (Builder $query) => $query->whereNull('max_invoices')->orWhereColumn('invoices_created', '<', 'max_invoices'));
    }

    /**
     * The contact the template bills, including a contact that was deleted since.
     *
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }

    /**
     * The company the template bills, including a company deleted since.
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
     * The user who created the template (null when that user was deleted).
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<RecurringInvoiceLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(RecurringInvoiceLine::class)->orderBy('position');
    }

    /**
     * The invoices made from this template.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
