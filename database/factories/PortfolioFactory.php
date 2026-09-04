<?php

namespace Database\Factories;

use App\Models\Portfolio;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Portfolio>
 */
class PortfolioFactory extends Factory
{
    protected $model = Portfolio::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Portefeuille '.fake()->unique()->words(2, true),
            'description' => fake()->sentence(),
            'manager' => fake()->company(),
            'currency' => fake()->randomElement((array) config('assets.currencies', ['XOF'])),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => ['is_active' => false]);
    }

    public function currency(string $currency): static
    {
        return $this->state(fn (array $attributes): array => ['currency' => $currency]);
    }
}
