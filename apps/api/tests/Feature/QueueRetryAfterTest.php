<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * A Redis job that is still running after `retry_after` seconds is released
 * to another worker: the delay must exceed the timeout of every Horizon
 * supervisor, or long jobs (backups: one hour) run twice.
 */
class QueueRetryAfterTest extends TestCase
{
    public function test_retry_after_exceeds_the_timeout_of_every_horizon_supervisor(): void
    {
        $retryAfter = (int) config('queue.connections.redis.retry_after');
        $defaults = (array) config('horizon.defaults');
        $supervisors = $defaults;

        foreach ((array) config('horizon.environments') as $environment => $overrides) {
            foreach ((array) $overrides as $name => $options) {
                $supervisors[$environment.':'.$name] = array_merge($defaults[$name] ?? [], (array) $options);
            }
        }

        $this->assertNotEmpty($supervisors);

        foreach ($supervisors as $name => $options) {
            if (($options['connection'] ?? 'redis') !== 'redis') {
                continue;
            }

            $this->assertGreaterThan(
                (int) ($options['timeout'] ?? 60),
                $retryAfter,
                "queue.connections.redis.retry_after must exceed the timeout of the Horizon supervisor [{$name}]."
            );
        }
    }

    public function test_the_default_does_not_depend_on_the_environment_file(): void
    {
        $config = file_get_contents(config_path('queue.php'));

        $this->assertMatchesRegularExpression("/env\('REDIS_QUEUE_RETRY_AFTER', (\d+)\)/", (string) $config);
        preg_match("/env\('REDIS_QUEUE_RETRY_AFTER', (\d+)\)/", (string) $config, $match);

        $timeouts = array_column((array) config('horizon.defaults'), 'timeout');

        $this->assertGreaterThan(max($timeouts), (int) $match[1]);
    }
}
