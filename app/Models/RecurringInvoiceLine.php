<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\RecurringInvoiceLineFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a recurring invoice template: a description, a quantity, a unit price and a tax rate. It stores no totals:
 * the generator hands the lines to `App\Services\Invoices\InvoiceLines`, which computes them.
 */
class RecurringInvoiceLine extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<RecurringInvoiceLineFactory> */
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'recurring_invoice_id',
        'position',
        'description',
        'quantity',
        'unit_price',
        'tax_rate',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'tax_rate' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<RecurringInvoice, $this>
     */
    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoice::class);
    }
}
