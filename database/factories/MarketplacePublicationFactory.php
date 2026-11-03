<?php

namespace Database\Factories;

use App\Models\MarketplacePublication;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MarketplacePublication>
 */
class MarketplacePublicationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'marketplace' => 'mercadolibre',
            'status' => MarketplacePublication::STATUS_PUBLISHED,
            'external_id' => 'ML-'.fake()->unique()->numerify('########'),
            'published_at' => now(),
        ];
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => MarketplacePublication::STATUS_FAILED,
            'external_id' => null,
            'published_at' => null,
        ]);
    }
}
