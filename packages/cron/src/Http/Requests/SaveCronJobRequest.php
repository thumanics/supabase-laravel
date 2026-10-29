<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Http\Requests;

use Closure;
use Illuminate\Validation\Rule;
use SupabaseLaravel\Cron\Data\CronJobData;
use SupabaseLaravel\Cron\Models\CronJob;
use SupabaseLaravel\Cron\Rules\CronExpressionRule;
use SupabaseLaravel\Cron\Support\AllowList;
use SupabaseLaravel\Cron\Support\CronSchedule;

/**
 * POST /cron/jobs and PUT/PATCH /cron/jobs/{job}: pg_cron's
 * `cron.schedule(name, schedule, command)` as a validated body. `target`
 * must be in the allow list of its `type`.
 */
class SaveCronJobRequest extends CronRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $required = $creating ? 'required' : 'sometimes';
        $jobId = $this->route('job');
        $jobId = $jobId instanceof CronJob ? $jobId->getKey() : $jobId;

        return [
            'name' => [$required, 'string', 'max:100', 'regex:/^[a-z0-9][a-z0-9_.:-]*$/i', Rule::unique('cron_jobs', 'name')->ignore($jobId)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'schedule' => [$required, 'string', 'max:100', new CronExpressionRule],
            'timezone' => ['sometimes', 'nullable', 'string', 'max:64', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== null && ! CronSchedule::isValidTimezone($value)) {
                    $fail('The :attribute must be a valid timezone identifier (e.g. Europe/Paris).');
                }
            }],
            'type' => [$required, 'string', Rule::in(CronJob::TYPES)],
            'target' => [$required, 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail): void {
                $type = (string) $this->input('type', $this->currentType());

                if (is_string($value) && ! app(AllowList::class)->allows($type, ltrim($value, '\\'))) {
                    $fail("The {$type} \":input\" is not in the cron allow list.");
                }
            }],
            'arguments' => ['sometimes', 'nullable', 'array', 'max:50'],
            'arguments.*' => [function (string $attribute, mixed $value, Closure $fail): void {
                $key = substr($attribute, strlen('arguments.'));

                if (preg_match('/^(--)?[a-zA-Z][a-zA-Z0-9_-]*$/', $key) !== 1) {
                    $fail("The argument name \"{$key}\" is invalid.");
                }

                $isScalar = static fn (mixed $item): bool => $item === null || is_scalar($item);

                if (! $isScalar($value) && ! (is_array($value) && array_is_list($value) && array_filter($value, static fn (mixed $item): bool => ! $isScalar($item)) === [])) {
                    $fail("The argument \"{$key}\" must be a scalar or a list of scalars.");
                }
            }],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => 'The name may only contain letters, digits, dots, colons, dashes and underscores.',
            'type.in' => 'The type must be "command" (artisan command) or "job" (job class).',
        ];
    }

    public function cronJobData(): CronJobData
    {
        return CronJobData::fromValidated($this->validated());
    }

    /**
     * On an update without `type`, the allow list of the stored type applies.
     */
    private function currentType(): string
    {
        $job = $this->route('job');

        return $job instanceof CronJob ? $job->type : '';
    }
}
