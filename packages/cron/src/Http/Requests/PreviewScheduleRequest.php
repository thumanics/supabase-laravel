<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Http\Requests;

use Closure;
use SupabaseLaravel\Cron\Rules\CronExpressionRule;
use SupabaseLaravel\Cron\Support\CronSchedule;

/**
 * POST /cron/preview: a cron expression (and its timezone) to explain
 * before it is saved. Same rules as SaveCronJobRequest for both fields.
 */
class PreviewScheduleRequest extends CronRequest
{
    public const MAX_RUNS = 10;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'schedule' => ['required', 'string', 'max:100', new CronExpressionRule],
            'timezone' => ['sometimes', 'nullable', 'string', 'max:64', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== null && ! CronSchedule::isValidTimezone($value)) {
                    $fail('The :attribute must be a valid timezone identifier (e.g. Europe/Paris).');
                }
            }],
            'count' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_RUNS],
        ];
    }

    public function schedule(): string
    {
        return trim((string) $this->validated('schedule'));
    }

    public function timezone(): ?string
    {
        $timezone = $this->validated('timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : null;
    }

    public function count(): int
    {
        return (int) ($this->validated('count') ?? 5);
    }
}
