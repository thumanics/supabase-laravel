<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Http\Requests;

use Illuminate\Validation\Rule;
use SupabaseLaravel\Cron\Models\CronJobRun;

/**
 * GET /cron/jobs/{job}/runs: optional filters.
 */
class ListCronJobRunsRequest extends CronRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', Rule::in(CronJobRun::STATUSES)],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? 25);
    }
}
