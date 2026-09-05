<?php

namespace App\Http\Requests;

use App\Models\AssetAlert;
use App\Models\AssetMetric;
use Illuminate\Validation\Rule;
use Orion\Http\Requests\Request;

/**
 * Validation of an alert.
 *
 * Nothing here is reachable in practice: AssetAlertPolicy refuses `create`,
 * `update`, `delete` and `batch`, because the only writer of the table is
 * AssetAlertEvaluator. The rules are declared anyway as defence in depth — if
 * a future change ever opened a write door, it would land on validated input
 * checked against config/assets.php rather than on free strings.
 *
 * Orion discovers this class by naming convention, so it also governs the read
 * endpoints; keeping it a plain Orion request leaves those untouched.
 */
class AssetAlertRequest extends Request
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function storeRules(): array
    {
        return [
            'asset_id' => ['required', 'integer', 'exists:assets,id'],
            'portfolio_id' => ['required', 'integer', 'exists:portfolios,id'],
            'type' => ['required', 'string', Rule::in(AssetAlert::availableTypes())],
            'metric' => ['nullable', 'string', Rule::in(AssetMetric::availableMetrics())],
            'severity' => ['required', 'string', Rule::in(AssetAlert::availableSeverities())],
            'status' => ['nullable', 'string', Rule::in(AssetAlert::availableStatuses())],
            'achievement_rate' => ['nullable', 'numeric'],
            'realised' => ['nullable', 'numeric'],
            'expected' => ['nullable', 'numeric'],
            'window_start' => ['required', 'date'],
            'window_end' => ['required', 'date', 'after_or_equal:window_start'],
            'days_covered' => ['nullable', 'integer', 'min:0'],
            'last_measured_on' => ['nullable', 'date'],
            'details' => ['nullable', 'array'],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function updateRules(): array
    {
        return [
            'type' => ['sometimes', 'required', 'string', Rule::in(AssetAlert::availableTypes())],
            'metric' => ['nullable', 'string', Rule::in(AssetMetric::availableMetrics())],
            'severity' => ['sometimes', 'required', 'string', Rule::in(AssetAlert::availableSeverities())],
            'status' => ['sometimes', 'required', 'string', Rule::in(AssetAlert::availableStatuses())],
            'achievement_rate' => ['nullable', 'numeric'],
            'realised' => ['nullable', 'numeric'],
            'expected' => ['nullable', 'numeric'],
            'window_start' => ['sometimes', 'required', 'date'],
            'window_end' => ['sometimes', 'required', 'date', 'after_or_equal:window_start'],
            'days_covered' => ['nullable', 'integer', 'min:0'],
            'last_measured_on' => ['nullable', 'date'],
            'details' => ['nullable', 'array'],
        ];
    }
}
