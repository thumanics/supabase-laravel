<?php

namespace App\Http\Resources;

use App\Models\PortfolioReport;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The archive view of one investor report, and the payload the UI polls after
 * a generation: `status` drives the spinner, `summary` feeds the on-screen
 * preview, and `download_url` appears only once the file exists.
 *
 * `file_path` is NEVER exposed. It is a private-disk path and the only way to
 * the bytes is the download route, which re-checks the status and the file.
 */
class PortfolioReportResource extends JsonResource
{
    /**
     * The plain payload, without the message envelope.
     *
     * @return array<string, mixed>
     */
    public static function payload(PortfolioReport $report): array
    {
        return [
            'id' => $report->id,
            'portfolio_id' => $report->portfolio_id,
            'title' => $report->title,
            'period' => $report->period,
            'period_start' => $report->period_start?->format('Y-m-d'),
            'period_end' => $report->period_end?->format('Y-m-d'),
            'status' => $report->status,
            'summary' => $report->summary,
            'filename' => $report->filename,
            'file_size' => $report->file_size === null ? null : (int) $report->file_size,
            'has_file' => $report->file_path !== null,
            'download_url' => $report->isCompleted() && $report->file_path !== null
                ? route('portfolio-reports.download', ['report' => $report->id])
                : null,
            'error' => $report->error,
            'generated_by' => $report->generated_by,
            'started_at' => $report->started_at,
            'finished_at' => $report->finished_at,
            'created_at' => $report->created_at,
            'updated_at' => $report->updated_at,
            'deleted_at' => $report->deleted_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray($request)
    {
        /** @var PortfolioReport $report */
        $report = $this->resource;

        $data = self::payload($report) + [
            'portfolio' => $this->whenLoaded('portfolio'),
            'generator' => $this->whenLoaded('generator'),
        ];

        if ($request->isMethod('get') && $request->route('portfolio_report')) {
            return [
                'message' => __('portfolio_reports.show'),
                'data' => $data,
            ];
        }

        if ($request->isMethod('delete')) {
            return [
                'message' => __('portfolio_reports.deleted'),
                'data' => $data,
            ];
        }

        return $data;
    }
}
