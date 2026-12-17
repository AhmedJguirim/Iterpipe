<?php

namespace Database\Factories;

use App\Enums\Currency;
use App\Enums\OrganizationPlan;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Organization>
 */
class OrganizationFactory extends Factory
{
    protected $model = Organization::class;

    /**
     * The slug is derived from the final name and gets a random suffix, so two factory organizations never collide on the unique slug index.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'slug' => fn (array $attributes): string => Str::slug($attributes['name']).'-'.Str::lower(Str::random(6)),
            'description' => fake()->optional()->sentence(),
            'personal_team' => false,
            'currency' => Currency::Usd,
            'created_by' => User::factory(),
        ];
    }

    public function timezone(string $timezone): static
    {
        return $this->state(fn (array $attributes) => [
            'timezone' => $timezone,
        ]);
    }

    public function paid(): static
    {
        return $this->state(fn (array $attributes) => [
            'plan' => OrganizationPlan::Paid,
        ]);
    }

    public function personal(): static
    {
        return $this->state(fn (array $attributes) => [
            'personal_team' => true,
        ]);
    }

    public function withBillingDetails(): static
    {
        return $this->state(fn (array $attributes) => [
            'legal_name' => 'Acme Studio SARL',
            'address_line' => '12 rue de la Paix',
            'zip' => '75002',
            'city' => 'Paris',
            'country' => 'France',
            'tax_id' => 'FR40303265045',
            'bank_details' => "IBAN FR76 3000 6000 0112 3456 7890 189\nBIC AGRIFRPP",
            'invoice_footer' => 'Late payment: 40 EUR fixed fee and 3x the legal interest rate.',
        ]);
    }
}
