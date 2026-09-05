<?php

namespace Database\Factories;

use App\Models\Portfolio;
use App\Models\PortfolioReport;
use App\Services\Reports\ReportPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PortfolioReport>
 */
class PortfolioReportFactory extends Factory
{
    protected $model = PortfolioReport::class;

    /**
     * The default state is the previous complete quarter, `pending` and with no
     * file — exactly what the generate endpoint creates before the job runs.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $period = ReportPeriod::derive(ReportPeriod::QUARTER);

        return [
            'portfolio_id' => Portfolio::factory(),
            'title' => 'Rapport trimestriel — '.$period->label(),
            'period' => $period->type,
            'period_start' => $period->startDate(),
            'period_end' => $period->endDate(),
            'status' => PortfolioReport::STATUS_PENDING,
            'summary' => null,
            'file_path' => null,
            'file_size' => null,
            'filename' => null,
            'error' => null,
            'generated_by' => null,
            'started_at' => null,
            'finished_at' => null,
        ];
    }

    public function forPortfolio(Portfolio $portfolio): static
    {
        return $this->state(fn (array $attributes): array => ['portfolio_id' => $portfolio->id]);
    }

    public function forPeriod(ReportPeriod $period): static
    {
        return $this->state(fn (array $attributes): array => [
            'period' => $period->type,
            'period_start' => $period->startDate(),
            'period_end' => $period->endDate(),
        ]);
    }

    public function processing(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => PortfolioReport::STATUS_PROCESSING,
            'started_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function completed(string $filePath = 'portfolio-reports/1/report.pdf', array $summary = []): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => PortfolioReport::STATUS_COMPLETED,
            'summary' => $summary,
            'file_path' => $filePath,
            'file_size' => 2048,
            'filename' => 'rapport.pdf',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);
    }

    public function failed(string $error = 'Le rendu du rapport a échoué.'): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => PortfolioReport::STATUS_FAILED,
            'error' => $error,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);
    }
}
