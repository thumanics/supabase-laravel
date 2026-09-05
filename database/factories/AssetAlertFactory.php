<?php

namespace Database\Factories;

use App\Models\Asset;
use App\Models\AssetAlert;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssetAlert>
 */
class AssetAlertFactory extends Factory
{
    protected $model = AssetAlert::class;

    /**
     * The default state is the one a dashboard opens on: a live
     * `underperformance` alert on production, over the rolling window ending
     * today.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $windowDays = max(1, (int) config('assets.alerts.window_days', 30));
        $end = CarbonImmutable::now()->startOfDay();
        $start = $end->subDays($windowDays - 1);

        $expected = fake()->randomFloat(4, 500, 5000);
        $rate = fake()->randomFloat(2, 20, 79);

        return [
            'asset_id' => Asset::factory()->operational(),
            // Overridden in `forAsset()`; the callback keeps a bare
            // `AssetAlert::factory()->create()` consistent with its asset.
            'portfolio_id' => fn (array $attributes) => Asset::find($attributes['asset_id'])?->portfolio_id,
            'type' => AssetAlert::TYPE_UNDERPERFORMANCE,
            'metric' => 'production',
            'severity' => AssetAlert::SEVERITY_CRITICAL,
            'status' => AssetAlert::STATUS_OPEN,
            'achievement_rate' => $rate,
            'realised' => round($expected * $rate / 100, 4),
            'expected' => $expected,
            'window_start' => $start->format('Y-m-d'),
            'window_end' => $end->format('Y-m-d'),
            'days_covered' => $windowDays,
            'last_measured_on' => $end->format('Y-m-d'),
            'details' => [],
            'raised_at' => now(),
            'last_evaluated_at' => now(),
        ];
    }

    public function forAsset(Asset $asset): static
    {
        return $this->state(fn (array $attributes): array => [
            'asset_id' => $asset->id,
            'portfolio_id' => $asset->portfolio_id,
        ]);
    }

    public function ofType(string $type): static
    {
        return $this->state(fn (array $attributes): array => [
            'type' => $type,
            'metric' => $type === AssetAlert::TYPE_MISSING_DATA ? null : ($attributes['metric'] ?? 'production'),
        ]);
    }

    public function metric(?string $metric): static
    {
        return $this->state(fn (array $attributes): array => ['metric' => $metric]);
    }

    public function severity(string $severity): static
    {
        return $this->state(fn (array $attributes): array => ['severity' => $severity]);
    }

    public function warning(): static
    {
        return $this->severity(AssetAlert::SEVERITY_WARNING);
    }

    public function critical(): static
    {
        return $this->severity(AssetAlert::SEVERITY_CRITICAL);
    }

    public function acknowledged(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => AssetAlert::STATUS_ACKNOWLEDGED,
            'acknowledged_at' => now(),
        ]);
    }

    public function resolved(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => AssetAlert::STATUS_RESOLVED,
            'resolved_at' => now(),
        ]);
    }
}
