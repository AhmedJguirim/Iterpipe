<?php

namespace Database\Factories;

use App\Enums\OwnerChangeType;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\OwnerChange;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OwnerChange>
 */
class OwnerChangeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contact_id' => Contact::factory(),
            'company_id' => null,
            'deal_id' => null,
            'organization_id' => fn (array $attributes): ?int => Contact::query()->withoutGlobalScope('organization')->whereKey($attributes['contact_id'])->value('organization_id'),
            'type' => OwnerChangeType::Assigned,
            'from_user_id' => null,
            'to_user_id' => User::factory(),
            'changed_by' => null,
            'changed_at' => now(),
        ];
    }

    public function forCompany(Company $company): static
    {
        return $this->state(['contact_id' => null, 'company_id' => $company->id, 'organization_id' => $company->organization_id]);
    }

    public function forDeal(Deal $deal): static
    {
        return $this->state(['contact_id' => null, 'deal_id' => $deal->id, 'organization_id' => $deal->organization_id]);
    }
}
