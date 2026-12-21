<?php

namespace Database\Factories;

use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecurringInvoiceLine>
 */
class RecurringInvoiceLineFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'recurring_invoice_id' => RecurringInvoice::factory(),
            'organization_id' => fn (array $attributes): ?int => RecurringInvoice::query()->withoutGlobalScope('organization')->whereKey($attributes['recurring_invoice_id'])->value('organization_id'),
            'position' => 1,
            'description' => fake()->sentence(3),
            'quantity' => '1.00',
            'unit_price' => '100.00',
            'tax_rate' => '0.00',
        ];
    }
}
