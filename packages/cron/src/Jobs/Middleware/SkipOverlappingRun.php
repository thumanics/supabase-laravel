<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Jobs\Middleware;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Psr\Log\LoggerInterface;

/**
 * WithoutOverlapping for the cron executions: one run per scheduled job at
 * a time, the lock expiring with the job's timeout (a worker killed
 * mid-run never leaves the job locked for good), and a run that finds the
 * lock taken is dropped WITH a warning in the log instead of silently.
 */
final class SkipOverlappingRun extends WithoutOverlapping
{
    public function __construct(string $key, int $expiresAfter)
    {
        parent::__construct($key, null, max(1, $expiresAfter));
    }

    /**
     * @param  object  $job
     * @param  callable(object): mixed  $next
     */
    public function handle($job, $next): void
    {
        $container = Container::getInstance();
        $key = $this->getLockKey($job);
        $lock = $container->make(CacheFactory::class)->store()->lock($key, $this->expiresAfter);

        if ($lock->get()) {
            try {
                $next($job);
            } finally {
                $lock->release();
            }

            return;
        }

        $container->make(LoggerInterface::class)->warning(
            'Cron execution skipped: the previous run still holds the lock',
            ['lock' => $key, 'expires_after' => $this->expiresAfter],
        );
    }
}
