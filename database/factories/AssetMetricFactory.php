<?php

namespace Database\Factories;

use App\Models\Asset;
use App\Models\AssetMetric;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssetMetric>
 */
class AssetMetricFactory extends Factory
{
    protected $model = AssetMetric::class;

    /**
     * The default state produces a `production` point, the metric every
     * dashboard opens on. `unit` is left to the metric's declared unit.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $metric = fake()->randomElement(AssetMetric::availableMetrics() ?: ['production']);

        return [
            'asset_id' => Asset::factory()->operational(),
            'metric' => $metric,
            'measured_on' => fake()->dateTimeBetween('-1 year', 'now')->format('Y-m-d'),
            'value' => fake()->randomFloat(4, 0, 1000),
            'unit' => AssetMetric::unitFor($metric),
            'source' => 'manual',
            'metric_import_id' => null,
            'created_by' => null,
        ];
    }

    public function forAsset(Asset $asset): static
    {
        return $this->state(fn (array $attributes): array => ['asset_id' => $asset->id]);
    }

    public function metric(string $metric): static
    {
        return $this->state(fn (array $attributes): array => [
            'metric' => $metric,
            'unit' => AssetMetric::unitFor($metric),
        ]);
    }

    public function on(string $measuredOn, float $value): static
    {
        return $this->state(fn (array $attributes): array => [
            'measured_on' => $measuredOn,
            'value' => $value,
        ]);
    }

    public function imported(): static
    {
        return $this->state(fn (array $attributes): array => ['source' => 'csv_import']);
    }
}
