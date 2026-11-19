<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Models\AlertRule;
use App\Services\Studio\Alerts\MetricCatalogue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/studio/alerts/rules and PUT /api/studio/alerts/rules/{rule}
 *
 * {name, enabled, metric, comparator, threshold, window_minutes,
 *  for_minutes, severity, channels[], repeat_minutes, notes}. On an update
 * every field is optional.
 */
class AlertRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    private function rule(): ?AlertRule
    {
        $rule = $this->route('rule');

        return $rule instanceof AlertRule ? $rule : ($rule === null ? null : AlertRule::query()->find((int) $rule));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $existing = $this->rule();
        $presence = $existing === null ? 'required' : 'sometimes';

        return [
            'name' => [$presence, 'string', 'min:1', 'max:120', 'not_regex:/[\r\n]/', Rule::unique('alert_rules', 'name')->ignore($existing?->id)],
            'enabled' => ['sometimes', 'boolean'],
            'metric' => [$presence, 'string', Rule::in(MetricCatalogue::keys())],
            'comparator' => [$presence, 'string', Rule::in(AlertRule::COMPARATORS)],
            'threshold' => [$presence, 'numeric', 'between:-1000000000,1000000000'],
            'window_minutes' => [$presence, 'integer', 'between:1,1440'],
            'for_minutes' => [$presence, 'integer', 'between:0,1440'],
            'severity' => [$presence, 'string', Rule::in(AlertRule::SEVERITIES)],
            'channels' => ['sometimes', 'array', 'max:50'],
            'channels.*' => ['integer', 'distinct', Rule::exists('alert_channels', 'id')],
            'repeat_minutes' => [$presence, 'integer', 'between:0,10080'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.unique' => __('alerts.rule_name_taken'),
            'name.not_regex' => __('alerts.no_line_break'),
            'metric.in' => __('alerts.metric_invalid'),
            'channels.*.exists' => __('alerts.channel_missing'),
        ];
    }
}
