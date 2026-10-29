<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use SupabaseLaravel\Cron\Support\CronSchedule;

/**
 * `schedule` must be a cron expression the scheduler can evaluate (five
 * fields or an @alias), as pg_cron's `cron.schedule()` requires.
 */
final class CronExpressionRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! CronSchedule::isValid($value)) {
            $fail('The :attribute must be a valid cron expression (five fields, e.g. "*/5 * * * *", or @hourly, @daily, @weekly, @monthly, @yearly).');
        }
    }
}
