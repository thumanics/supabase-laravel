<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Services\Studio\MaintenanceMode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/studio/maintenance: the whole state. `message` is one free text,
 * `messages` the text per language (fr, en, pt); `until` (planned end) and
 * `scheduled_at` (announced start) are ISO 8601 instants or null.
 */
class MaintenanceRequest extends FormRequest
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
        $rules = [
            'enabled' => ['required', 'boolean'],
            'message' => ['nullable', 'string', 'max:1000'],
            'messages' => ['nullable', 'array'],
            'until' => ['nullable', 'date'],
            'scheduled_at' => ['bail', 'nullable', 'date', $this->startInTheFuture(...)],
        ];

        if ($this->boolean('enabled')) {
            $rules['until'][] = 'after:now';
        }

        foreach (MaintenanceMode::LOCALES as $locale) {
            $rules['messages.'.$locale] = ['nullable', 'string', 'max:1000'];
        }

        if ($this->filled('scheduled_at')) {
            $rules['until'][] = 'after:scheduled_at';
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'until.after' => __('studio.maintenance_until_after'),
        ];
    }

    /**
     * An announced start is in the future, unless it is the one already stored
     * (an announcement being resent unchanged, a window that is running).
     */
    private function startInTheFuture(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        $stored = app(MaintenanceMode::class)->state()['scheduled_at'];
        $given = CarbonImmutable::parse($value);

        if ($given->greaterThan(CarbonImmutable::now()) || ($stored !== null && $stored->equalTo($given))) {
            return;
        }

        $fail((string) __('studio.maintenance_start_past'));
    }
}
