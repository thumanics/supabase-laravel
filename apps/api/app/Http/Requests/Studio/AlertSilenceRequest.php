<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/studio/alerts/silences: {rule_id (null: every rule), until, reason}.
 */
class AlertSilenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'rule_id' => ['nullable', 'integer', Rule::exists('alert_rules', 'id')],
            'until' => ['required', 'date', 'after:now', 'before:+1 year'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'until.after' => __('alerts.silence_until_future'),
            'until.before' => __('alerts.silence_until_far'),
            'rule_id.exists' => __('alerts.rule_missing'),
        ];
    }
}
