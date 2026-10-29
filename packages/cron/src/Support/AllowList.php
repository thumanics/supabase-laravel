<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Support;

use Illuminate\Contracts\Config\Repository;
use SupabaseLaravel\Cron\Models\CronJob;

/**
 * What a scheduled job may run: the artisan commands of
 * `cron.allowed_commands` and the job classes of `cron.allowed_jobs`.
 * Checked by the API when a job is written and by the runner before every
 * execution.
 */
final class AllowList
{
    public function __construct(private readonly Repository $config) {}

    /**
     * @return list<string>
     */
    public function commands(): array
    {
        return $this->names('cron.allowed_commands');
    }

    /**
     * @return list<string>
     */
    public function jobs(): array
    {
        return $this->names('cron.allowed_jobs');
    }

    public function allows(string $type, string $target): bool
    {
        return match ($type) {
            CronJob::TYPE_COMMAND => in_array($target, $this->commands(), true),
            CronJob::TYPE_JOB => in_array(ltrim($target, '\\'), $this->jobs(), true),
            default => false,
        };
    }

    /**
     * @return list<string>
     */
    private function names(string $key): array
    {
        $names = [];

        foreach ((array) $this->config->get($key, []) as $name) {
            if (is_string($name) && $name !== '') {
                $names[] = ltrim($name, '\\');
            }
        }

        return array_values(array_unique($names));
    }
}
