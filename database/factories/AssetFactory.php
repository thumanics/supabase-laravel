<?php

namespace Database\Factories;

use App\Models\Asset;
use App\Models\Portfolio;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Asset>
 */
class AssetFactory extends Factory
{
    protected $model = Asset::class;

    /**
     * `capacity_unit` and `currency` are left null on purpose: the default
     * state exercises the inheritance (type default unit, portfolio currency).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'portfolio_id' => Portfolio::factory(),
            'name' => 'Site '.fake()->unique()->words(2, true),
            'reference' => strtoupper(fake()->unique()->bothify('???-####')),
            'type' => fake()->randomElement(array_keys((array) config('assets.types', ['other' => []]))),
            'status' => fake()->randomElement((array) config('assets.statuses', ['planned'])),
            'operator' => fake()->company(),
            'site' => fake()->city(),
            'latitude' => fake()->latitude(4, 15),
            'longitude' => fake()->longitude(-17, 3),
            'capacity_value' => fake()->randomFloat(3, 1, 500),
            'capacity_unit' => null,
            'commissioned_at' => fake()->dateTimeBetween('-6 years', 'now')->format('Y-m-d'),
            'expected_annual_production' => fake()->randomFloat(3, 100, 100000),
            'expected_annual_revenue' => fake()->randomFloat(2, 1000, 5000000),
            'currency' => null,
            'notes' => null,
        ];
    }

    public function ofType(string $type): static
    {
        return $this->state(fn (array $attributes): array => ['type' => $type]);
    }

    public function withStatus(string $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function operational(): static
    {
        return $this->withStatus('operational');
    }

    public function forPortfolio(Portfolio $portfolio): static
    {
        return $this->state(fn (array $attributes): array => ['portfolio_id' => $portfolio->id]);
    }
}
