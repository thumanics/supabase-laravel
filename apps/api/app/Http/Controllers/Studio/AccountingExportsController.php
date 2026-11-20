<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Actions\Backups\BackupDownloadGrants;
use App\Models\Accounting\Journal;
use App\Models\User;
use App\Services\Accounting\AccountingException;
use App\Services\Accounting\AccountingReports;
use App\Services\Accounting\AccountingSettings;
use App\Services\Accounting\ReportExporter;
use App\Services\Accounting\ReportFilters;
use App\Services\Payments\PaymentMoney;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Studio > Comptabilité > Exports. As for the backups, the browser follows a
 * temporary signed link without the session:
 *
 * - POST /api/studio/accounting/exports/link   (administrator) the filters in, a link out
 * - GET  /api/accounting/exports/download      (signed, one minute, one use, for the administrator it was issued to)
 */
class AccountingExportsController extends AccountingController
{
    public const LINK_MINUTES = 1;

    public function link(Request $request, AccountingSettings $settings, BackupDownloadGrants $grants): JsonResponse
    {
        $data = $this->filters($request);
        $userId = $request->user()?->getAuthIdentifier();

        abort_if(! is_int($userId) && ! is_string($userId), 403);

        $expires = now()->addMinutes(self::LINK_MINUTES);
        $grant = $grants->issue($this->grantName($data['report'], $data['format']), $userId, self::LINK_MINUTES * 60);

        $this->audit($request, 'export_link', ['report' => $data['report'], 'format' => $data['format']]);

        return new JsonResponse(['data' => [
            'url' => URL::temporarySignedRoute('accounting.exports.download', $expires, array_filter($data + ['grant' => $grant], fn ($v): bool => $v !== null && $v !== '')),
            'expires_at' => $expires->toIso8601String(),
        ]]);
    }

    public function download(Request $request, AccountingReports $reports, ReportExporter $exporter, BackupDownloadGrants $grants, AccountingSettings $settings): Response
    {
        $data = $this->filters($request);
        $userId = $grants->redeem((string) $request->query('grant', ''), $this->grantName($data['report'], $data['format']));

        abort_if($userId === null, 404, 'This download link was already used or is unknown.');

        $user = User::query()->find($userId);

        abort_if(! $user instanceof User || $user->is_blocked || ! $user->hasRole('admin'), 403);

        $filters = ReportFilters::fromArray($data, $settings->currency());
        $definition = $reports->definition($data['report'], $filters);

        activity('studio')->causedBy($user)->event('accounting.export_downloaded')
            ->withProperties(['report' => $data['report'], 'format' => $data['format'], 'ip' => $request->ip()])->log('studio accounting');

        if ($data['format'] === 'csv') {
            return $exporter->csv($definition, $filters);
        }

        try {
            return $exporter->pdf($definition, $filters);
        } catch (AccountingException $e) {
            return new JsonResponse(['message' => 'This statement is too long for a PDF: export it as CSV.', 'code' => $e->reason], 422);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        return $request->validate([
            'report' => ['required', 'string', Rule::in(AccountingReports::ALL)],
            'format' => ['required', 'string', Rule::in(['csv', 'pdf'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'journal' => ['nullable', 'string', Rule::exists(Journal::class, 'code')],
            'currency' => ['nullable', 'string', Rule::in(array_keys(PaymentMoney::EXPONENTS))],
            'include_drafts' => ['nullable', 'boolean'],
        ]) + ['from' => null, 'to' => null, 'journal' => null, 'currency' => null, 'include_drafts' => null];
    }

    private function grantName(string $report, string $format): string
    {
        return 'accounting-export:'.$report.':'.$format;
    }
}
