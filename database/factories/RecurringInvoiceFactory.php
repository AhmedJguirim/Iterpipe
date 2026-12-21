<?php

namespace Database\Factories;

use App\Enums\Currency;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecurringInvoice>
 */
class RecurringInvoiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'contact_id' => fn (array $attributes) => Contact::factory()->state(['organization_id' => $attributes['organization_id']]),
            'company_id' => null,
            'deal_id' => null,
            'currency' => Currency::Usd,
            'payment_terms' => 30,
            'default_tax_rate' => 0,
            'tax_exempt_note' => null,
            'notes' => null,
            'day_of_month' => 1,
            'starts_on' => '2027-01-01',
            'ends_on' => null,
            'max_invoices' => null,
            'next_issue_on' => '2027-01-01',
            'paused_at' => null,
            'created_by' => null,
        ];
    }

    /**
     * A template billed to the company, without a contact person unless asked for one (created in the company's organization).
     */
    public function billedToCompany(Company $company, bool $withContact = false): static
    {
        return $this->state(fn (): array => [
            'organization_id' => $company->organization_id,
            'company_id' => $company->id,
            'contact_id' => $withContact
                ? Contact::factory()->state(['organization_id' => $company->organization_id])
                : null,
        ]);
    }
}
