<?php

namespace App\Http\Controllers;

use App\Http\Requests\PortfolioReportRequest;
use App\Http\Resources\Collections\PortfolioReportCollection;
use App\Http\Resources\PortfolioReportResource;
use App\Jobs\GeneratePortfolioReportJob;
use App\Models\Portfolio;
use App\Models\PortfolioReport;
use App\Policies\PortfolioReportPolicy;
use App\Services\Reports\ReportPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Orion\Http\Controllers\Controller;
use Orion\Http\Requests\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The archive of investor reports.
 *
 * Reads are open to any authenticated account so the fund can pull an old
 * quarter back out; `create` and `update` are refused by PortfolioReportPolicy,
 * because the single way a row appears here is the generate action below.
 */
class PortfolioReportController extends Controller
{
    protected $model = PortfolioReport::class;

    protected $policy = PortfolioReportPolicy::class;

    protected $resource = PortfolioReportResource::class;

    protected $collectionResource = PortfolioReportCollection::class;

    /**
     * Pinned to Orion's base request on purpose. Orion otherwise auto-discovers
     * App\Http\Requests\PortfolioReportRequest by naming convention, and that
     * class guards the GENERATE endpoint (admin only, a portfolio in the
     * route): it would refuse every read of this resource.
     */
    protected $request = Request::class;

    public function limit(): int
    {
        return config('app.limit_pagination');
    }

    public function maxLimit(): int
    {
        return config('app.max_pagination');
    }

    /**
     * @return array<int, string>
     */
    public function searchableBy(): array
    {
        return ['title', 'status', 'period'];
    }

    /**
     * @return array<int, string>
     */
    public function sortableBy(): array
    {
        return ['period_start', 'period_end', 'status', 'created_at', 'finished_at'];
    }

    /**
     * @return array<int, string>
     */
    public function filterableBy(): array
    {
        return ['id', 'portfolio_id', 'status', 'period', 'period_start', 'period_end', 'generated_by', 'created_at'];
    }

    /**
     * @return array<int, string>
     */
    public function includes(): array
    {
        return ['portfolio', 'generator'];
    }

    /**
     * Newest period first: an archive is read from the top.
     *
     * @param  array<int, string>  $requestedRelations
     */
    protected function buildFetchQuery(Request $request, array $requestedRelations): Builder
    {
        $query = parent::buildFetchQuery($request, $requestedRelations);

        if ($request->get('sort', []) === []) {
            $query->orderByDesc('period_start')->orderByDesc('id');
        }

        return $query;
    }

    /**
     * POST /api/portfolios/{portfolio:slug}/reports
     *
     * Creates (or resets) the row for the period, hands the figures and the PDF
     * render to a queued job, and answers 202 with the row the UI then polls on
     * /api/portfolio-reports/{id}.
     *
     * Regenerating a period does NOT pile up a second row: the UNIQUE
     * (portfolio_id, period_start, period_end) is honoured by reusing the
     * existing row — its old file is deleted first, so the disk never keeps a
     * PDF no row points at.
     */
    public function generate(PortfolioReportRequest $request, Portfolio $portfolio): JsonResponse
    {
        $period = $request->reportPeriod();

        $title = $request->filled('title')
            ? (string) $request->input('title')
            : $period->defaultTitle((string) $portfolio->name);

        $report = $this->replaceExisting($portfolio, $period, $request->user()?->id, $title)
            ?? PortfolioReport::create([
                'portfolio_id' => $portfolio->id,
                'title' => $title,
                'period' => $period->type,
                'period_start' => $period->startDate(),
                'period_end' => $period->endDate(),
                'status' => PortfolioReport::STATUS_PENDING,
                'generated_by' => $request->user()?->id,
            ]);

        GeneratePortfolioReportJob::dispatch($report->id);

        return response()->json([
            'message' => 'The report was accepted and is being generated.',
            'data' => PortfolioReportResource::payload($report->fresh()),
        ], 202);
    }

    /**
     * GET /api/portfolio-reports/{report}/download
     *
     * 404 when the report or its file is gone, 409 while it is not completed —
     * a caller must never receive a truncated or stale PDF because the job was
     * still running.
     */
    public function download(HttpRequest $request, string $report): StreamedResponse|JsonResponse
    {
        $model = PortfolioReport::query()->find($report);

        if ($model === null) {
            return response()->json(['message' => 'Unknown report.'], 404);
        }

        Gate::authorize('view', $model);

        if (! $model->isCompleted()) {
            return response()->json([
                'message' => 'This report is not ready yet.',
                'status' => $model->status,
            ], 409);
        }

        $disk = PortfolioReport::disk();
        $path = (string) $model->file_path;

        if ($path === '' || ! Storage::disk($disk)->exists($path)) {
            return response()->json(['message' => 'The report file is no longer available.'], 404);
        }

        return Storage::disk($disk)->download(
            $path,
            $model->filename ?: 'rapport-'.$model->id.'.pdf',
            ['Content-Type' => 'application/pdf']
        );
    }

    /**
     * The row already covering this exact period, reset to `pending` and
     * stripped of its previous file. Soft-deleted rows are reused too: the
     * unique index counts them, and resurrecting one is what "regenerate"
     * means to the user.
     */
    private function replaceExisting(Portfolio $portfolio, ReportPeriod $period, ?int $generatedBy, string $title): ?PortfolioReport
    {
        $existing = PortfolioReport::withTrashed()
            ->where('portfolio_id', $portfolio->id)
            ->whereDate('period_start', $period->startDate())
            ->whereDate('period_end', $period->endDate())
            ->first();

        if ($existing === null) {
            return null;
        }

        $this->deleteFile($existing);
        $existing->resetForRegeneration($generatedBy, $title);

        return $existing;
    }

    private function deleteFile(PortfolioReport $report): void
    {
        $path = (string) $report->file_path;

        if ($path === '') {
            return;
        }

        $disk = PortfolioReport::disk();

        if (Storage::disk($disk)->exists($path)) {
            Storage::disk($disk)->delete($path);
        }
    }
}
