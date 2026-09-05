<?php

namespace App\Console\Commands;

use App\Models\Asset;
use App\Models\Portfolio;
use App\Services\Alerts\AssetAlertEvaluator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The nightly pass that turns measurements into alerts.
 *
 * Scheduled daily in routes/console.php with `withoutOverlapping()`: the
 * evaluator is idempotent by construction (it updates the live alert instead of
 * raising a second one), but two concurrent passes would still race on the same
 * rows for nothing.
 *
 * Assets are streamed with `chunkById` rather than loaded at once — a fund with
 * ten thousand sites must not need ten thousand models in memory to be judged.
 */
class EvaluateAssetAlerts extends Command
{
    protected $signature = 'assets:evaluate-alerts
        {--portfolio= : Restrict the pass to one portfolio, by slug or id}
        {--date= : Reference date of the evaluation (Y-m-d), defaults to today}
        {--dry-run : Report what would change without writing anything}';

    protected $description = 'Evaluate the underperformance and missing-data alerts of the measuring assets';

    public function handle(AssetAlertEvaluator $evaluator): int
    {
        $dryRun = (bool) $this->option('dry-run');

        try {
            $reference = $this->resolveDate();
        } catch (Throwable $exception) {
            $this->error('Invalid --date: expected a Y-m-d date.');

            return self::FAILURE;
        }

        $portfolio = $this->resolvePortfolio();

        if ($portfolio === false) {
            $this->error('Unknown portfolio: '.$this->option('portfolio'));

            return self::FAILURE;
        }

        $summary = AssetAlertEvaluator::EMPTY_SUMMARY;

        Asset::query()
            // Filtering on the measuring statuses here as well as in the
            // evaluator is not redundant: it keeps a fund's planned and
            // decommissioned sites out of the chunks entirely. The evaluator
            // keeps its own check because it is callable without this command.
            ->operational()
            ->when($portfolio !== null, fn ($query) => $query->where('portfolio_id', $portfolio->id))
            ->orderBy('id')
            ->chunkById(200, function ($assets) use ($evaluator, $reference, $dryRun, &$summary): void {
                foreach ($evaluator->evaluateMany($assets, $reference, $dryRun) as $key => $count) {
                    $summary[$key] += $count;
                }
            });

        $this->renderSummary($summary, $reference, $portfolio, $dryRun);

        if (! $dryRun && ($summary['raised'] > 0 || $summary['escalated'] > 0 || $summary['resolved'] > 0)) {
            Log::info('Asset alert evaluation completed.', [
                'reference_date' => $reference->format('Y-m-d'),
                'portfolio' => $portfolio?->slug,
            ] + $summary);
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $summary
     */
    private function renderSummary(array $summary, CarbonImmutable $reference, ?Portfolio $portfolio, bool $dryRun): void
    {
        $this->line(sprintf(
            'Reference date %s%s%s',
            $reference->format('Y-m-d'),
            $portfolio !== null ? ' — portfolio '.$portfolio->slug : ' — every portfolio',
            $dryRun ? ' — DRY RUN, nothing written' : ''
        ));

        $this->table(
            ['Assets evaluated', 'Skipped', 'Raised', 'Escalated', 'Updated', 'Resolved'],
            [[
                $summary['evaluated'],
                $summary['skipped'],
                $summary['raised'],
                $summary['escalated'],
                $summary['updated'],
                $summary['resolved'],
            ]]
        );
    }

    private function resolveDate(): CarbonImmutable
    {
        $date = $this->option('date');

        if (blank($date)) {
            return CarbonImmutable::now()->startOfDay();
        }

        return CarbonImmutable::createFromFormat('Y-m-d', (string) $date)->startOfDay();
    }

    /**
     * @return Portfolio|null|false `false` means "asked for one, and it does
     *                              not exist" — distinct from "no filter".
     */
    private function resolvePortfolio(): Portfolio|false|null
    {
        $key = $this->option('portfolio');

        if (blank($key)) {
            return null;
        }

        $portfolio = Portfolio::query()
            ->where('slug', (string) $key)
            ->when(ctype_digit((string) $key), fn ($query) => $query->orWhere('id', (int) $key))
            ->first();

        return $portfolio ?? false;
    }
}
