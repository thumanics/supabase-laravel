<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use SupabaseLaravel\Cron\Contracts\AdminResolver;
use SupabaseLaravel\Cron\Exceptions\CronException;

/**
 * Every /cron request: administrators only, checked before validation.
 */
abstract class CronRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(AdminResolver::class)->isAdmin($this->user());
    }

    protected function failedAuthorization(): void
    {
        throw CronException::forbidden();
    }
}
