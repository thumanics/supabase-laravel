<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Http\Requests;

use Illuminate\Validation\Rule;
use SupabaseLaravel\Cron\Models\CronJob;
use SupabaseLaravel\Cron\Models\CronJobRun;

/**
 * GET /cron/jobs: optional filters.
 */
class ListCronJobsRequest extends CronRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'active' => ['sometimes', 'boolean'],
            'type' => ['sometimes', 'string', Rule::in(CronJob::TYPES)],
            'last_status' => ['sometimes', 'string', Rule::in(CronJobRun::STATUSES)],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? 25);
    }
}
