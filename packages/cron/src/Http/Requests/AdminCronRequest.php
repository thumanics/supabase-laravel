<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Http\Requests;

/**
 * GET /cron/jobs/{job}, DELETE /cron/jobs/{job}, POST /cron/jobs/{job}/run
 * and GET /cron/allow-list: no body, administrators only.
 */
class AdminCronRequest extends CronRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
