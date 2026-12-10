<?php

namespace Database\Factories;

use App\Models\CatalogItem;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CatalogItem>
 */
class CatalogItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->unique()->words(2, true),
            'description' => null,
            'unit_price' => '650.00',
            'tax_rate' => null,
        ];
    }
}
