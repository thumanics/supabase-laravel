<?php

namespace Database\Factories;

use App\Models\Asset;
use App\Models\MetricImport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MetricImport>
 */
class MetricImportFactory extends Factory
{
    protected $model = MetricImport::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'asset_id' => Asset::factory(),
            'filename' => fake()->slug(2).'.csv',
            'stored_path' => null,
            'source' => 'csv_import',
            'status' => MetricImport::STATUS_PENDING,
            'rows_total' => 0,
            'rows_imported' => 0,
            'rows_updated' => 0,
            'rows_rejected' => 0,
            'errors' => null,
            'started_at' => null,
            'finished_at' => null,
            'imported_by' => null,
        ];
    }

    public function completed(int $imported = 10, int $updated = 0, int $rejected = 0): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => MetricImport::STATUS_COMPLETED,
            'rows_total' => $imported + $updated + $rejected,
            'rows_imported' => $imported,
            'rows_updated' => $updated,
            'rows_rejected' => $rejected,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);
    }

    public function failed(string $message = 'The uploaded file could not be read.'): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => MetricImport::STATUS_FAILED,
            'errors' => [['line' => 0, 'column' => 'file', 'message' => $message]],
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);
    }

    public function forAsset(Asset $asset): static
    {
        return $this->state(fn (array $attributes): array => ['asset_id' => $asset->id]);
    }
}
