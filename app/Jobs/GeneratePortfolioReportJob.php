<?php

namespace App\Jobs;

use App\Models\PortfolioReport;
use App\Services\Reports\PortfolioReportBuilder;
use App\Services\Reports\ReportPeriod;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Computes the figures of an investor report and renders them to a PDF, out of
 * the request cycle: a portfolio of two hundred assets is a few thousand
 * aggregate queries plus a dompdf render, which no HTTP timeout should have to
 * sit through.
 *
 * Only the row id travels, never the model: the row is rewritten (status,
 * summary, file) and a serialized copy would be stale by the time a worker
 * picks it up.
 */
class GeneratePortfolioReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * A render is deterministic: a retry would only re-fail, and would leave a
     * second orphan file on the disk behind it.
     */
    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly int $portfolioReportId)
    {
        $this->onQueue((string) config('assets.reports.queue', 'default'));
    }

    public function handle(PortfolioReportBuilder $builder): void
    {
        $report = PortfolioReport::query()->with('portfolio')->find($this->portfolioReportId);

        if ($report === null || $report->isFinished()) {
            return;
        }

        $portfolio = $report->portfolio;

        if ($portfolio === null) {
            $report->markFailed('Le portefeuille de ce rapport n’existe plus.');

            return;
        }

        $report->markProcessing();

        $disk = PortfolioReport::disk();
        $path = null;

        try {
            $period = new ReportPeriod(
                (string) $report->period,
                CarbonImmutable::parse($report->period_start)->startOfDay(),
                CarbonImmutable::parse($report->period_end)->startOfDay(),
            );

            $summary = $builder->build($portfolio, $period);

            $pdf = Pdf::loadView('reports.portfolio', [
                'summary' => $summary,
                'title' => (string) $report->title,
            ])
                ->setPaper((string) config('assets.reports.paper', 'a4'))
                // Without subsetting dompdf embeds the whole DejaVu family and
                // every report weighs ~900 KB; the archive is quarterly and
                // permanent, so the accented glyphs are worth exactly what they
                // cost and nothing more.
                ->setOption('isFontSubsettingEnabled', true);

            $contents = $pdf->output();

            $directory = trim((string) config('assets.reports.directory', 'portfolio-reports'), '/');
            $path = $directory.'/'.$portfolio->id.'/'.Str::uuid().'.pdf';

            if (! Storage::disk($disk)->put($path, $contents)) {
                throw new \RuntimeException('Le fichier du rapport n’a pas pu être enregistré.');
            }

            $report->markCompleted(
                $summary,
                $path,
                (int) (Storage::disk($disk)->size($path) ?: strlen($contents)),
                $period->fileStem((string) ($portfolio->slug ?? $portfolio->id)).'.pdf',
            );
        } catch (Throwable $exception) {
            // Never leave a half-written file behind: a `failed` row pointing at
            // no file is honest, an orphan PDF nobody can reach is landfill.
            if ($path !== null && Storage::disk($disk)->exists($path)) {
                Storage::disk($disk)->delete($path);
            }

            Log::error('GeneratePortfolioReportJob failed for report '.$this->portfolioReportId.': '.$exception->getMessage());

            $report->markFailed($exception->getMessage());
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('GeneratePortfolioReportJob stopped for report '.$this->portfolioReportId.': '.($exception?->getMessage() ?? 'unknown'));

        $report = PortfolioReport::find($this->portfolioReportId);

        if ($report === null || $report->isFinished()) {
            return;
        }

        $report->markFailed('Le worker de génération s’est arrêté : '.($exception?->getMessage() ?? 'erreur inconnue'));
    }
}
