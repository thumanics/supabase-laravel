<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Services\Studio\Alerts\AlertEvaluator;
use App\Services\Studio\DatabaseProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * GET /api/health: public, shaped for uptime monitors, no secrets.
 */
class HealthTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_is_ok_when_everything_answers(): void
    {
        Cache::forever(AlertEvaluator::HEARTBEAT_KEY, now()->getTimestamp() - 30);

        $response = $this->getJson('/api/health')->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database', 'ok')
            ->assertJsonPath('checks.cache', 'ok')
            ->assertJsonPath('checks.scheduler', 'ok')
            ->assertJsonPath('checks.storage', 'ok');

        $this->assertContains($response->json('checks.queue'), ['ok', 'unknown']);
        $this->assertSame(['status', 'checks', 'time'], array_keys($response->json()));
        $this->assertSame(['database', 'cache', 'queue', 'scheduler', 'storage'], array_keys($response->json('checks')));
    }

    public function test_a_stale_scheduler_is_degraded_but_still_200(): void
    {
        $this->getJson('/api/health')->assertOk()->assertJsonPath('status', 'degraded')->assertJsonPath('checks.scheduler', 'fail');

        Cache::forever(AlertEvaluator::HEARTBEAT_KEY, now()->getTimestamp() - 400);
        $this->getJson('/api/health')->assertOk()->assertJsonPath('checks.scheduler', 'fail');
    }

    public function test_a_failing_database_is_down_with_a_503_and_no_error_text(): void
    {
        $this->app->instance(DatabaseProbe::class, new class extends DatabaseProbe
        {
            public function rows(string $sql, array $bindings = [], int $timeoutMs = self::DEFAULT_TIMEOUT_MS, ?string $connection = null): array
            {
                throw new RuntimeException('password authentication failed for user "secret_user"');
            }
        });

        $response = $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('status', 'down')->assertJsonPath('checks.database', 'fail');

        $this->assertStringNotContainsString('secret_user', $response->getContent());
    }

    public function test_a_waiting_job_that_nobody_takes_degrades_the_queue(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.driver' => 'database']);
        Cache::forever(AlertEvaluator::HEARTBEAT_KEY, now()->getTimestamp());

        $this->getJson('/api/health')->assertJsonPath('checks.queue', 'ok');

        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->subMinutes(30)->getTimestamp(), 'created_at' => now()->subMinutes(30)->getTimestamp()]);

        $this->getJson('/api/health')->assertOk()->assertJsonPath('status', 'degraded')->assertJsonPath('checks.queue', 'fail');
    }

    public function test_it_is_not_counted_in_the_api_metrics(): void
    {
        $this->assertTrue(Str::is((array) config('studio.reports.ignored_routes'), 'health'));
    }
}
