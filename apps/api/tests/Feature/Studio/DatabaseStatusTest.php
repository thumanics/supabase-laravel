<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Http\Controllers\Studio\DatabaseStatusController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Studio > Database: an administrator reads the state of the archiving and
 * of the replica. The test server has neither: the shape is checked, and
 * that a block which cannot be read is said so instead of failing the page.
 */
class DatabaseStatusTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/studio/database/status';

    public function test_an_administrator_reads_the_state_of_the_database(): void
    {
        $this->signIn('admin');

        $response = $this->getJson(self::URL)->assertOk()->assertJsonStructure(['data' => [
            'checked_at',
            'primary' => ['available', 'reason', 'version', 'in_recovery', 'wal_level', 'archive_mode', 'archive_command_set', 'archive_timeout', 'current_lsn', 'database_size'],
            'archiving' => ['available', 'reason', 'enabled', 'archived_count', 'last_archived_wal', 'last_archived_time', 'failed_count', 'last_failed_wal', 'last_failed_time', 'healthy', 'restorable_until', 'restorable_age_seconds'],
            'replicas' => ['available', 'reason', 'items'],
            'read_connection' => ['configured', 'host', 'port', 'reachable', 'reason', 'in_recovery', 'replay_lag_seconds', 'data_api'],
            'restore' => ['script', 'directory', 'target', 'command', 'steps'],
        ]]);

        $primary = $response->json('data.primary');
        $this->assertTrue($primary['available']);
        $this->assertFalse($primary['in_recovery']);
        $this->assertMatchesRegularExpression('/^\d+/', $primary['version']);
        $this->assertMatchesRegularExpression('/^[0-9A-F]+\/[0-9A-F]+$/', $primary['current_lsn']);
        $this->assertGreaterThan(0, $primary['database_size']);
        $this->assertIsInt($primary['archive_timeout']);
        $this->assertContains($primary['archive_command_set'], [true, false, null]);

        $archiving = $response->json('data.archiving');
        $this->assertTrue($archiving['available']);
        $this->assertIsBool($archiving['enabled']);
        $this->assertIsBool($archiving['healthy']);
        $this->assertIsInt($archiving['archived_count']);
        if (! $archiving['enabled']) {
            $this->assertFalse($archiving['healthy']);
            $this->assertNull($archiving['restorable_until']);
            $this->assertNull($archiving['restorable_age_seconds']);
        }

        $this->assertIsArray($response->json('data.replicas.items'));
    }

    public function test_the_read_connection_is_not_probed_when_it_is_the_primary(): void
    {
        $this->signIn('admin');
        config(['database.connections.pgsql_read.host' => config('database.connections.pgsql.host')]);
        config(['database.connections.pgsql_read.port' => config('database.connections.pgsql.port')]);

        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.read_connection', [
            'configured' => false,
            'host' => null,
            'port' => null,
            'reachable' => null,
            'reason' => null,
            'in_recovery' => null,
            'replay_lag_seconds' => null,
            'data_api' => false,
        ]);
    }

    public function test_it_says_whether_the_data_api_reads_from_the_read_connection(): void
    {
        $this->signIn('admin');

        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.read_connection.data_api', false);

        config(['rest.read_connection' => 'pgsql_read']);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.read_connection.data_api', true);

        // Another connection than the one this block describes.
        config(['rest.read_connection' => 'pgsql']);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.read_connection.data_api', false);
    }

    public function test_a_replica_that_does_not_answer_is_reported_not_fatal(): void
    {
        $this->signIn('admin');
        config(['database.connections.pgsql_read.host' => '127.0.0.1', 'database.connections.pgsql_read.port' => '1']);

        $response = $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.read_connection.configured', true)
            ->assertJsonPath('data.read_connection.host', '127.0.0.1')
            ->assertJsonPath('data.read_connection.port', 1)
            ->assertJsonPath('data.read_connection.reachable', false)
            ->assertJsonPath('data.read_connection.in_recovery', null)
            ->assertJsonPath('data.primary.available', true);

        $this->assertContains($response->json('data.read_connection.reason'), ['unreachable', 'timeout', 'error']);
    }

    public function test_a_probe_that_fails_makes_its_block_unavailable_only(): void
    {
        $this->signIn('admin');
        $this->app->bind(DatabaseStatusController::class, fn () => new class extends DatabaseStatusController
        {
            protected function rows(?string $connection, string $sql): array
            {
                if (str_contains($sql, 'pg_stat_archiver') || str_contains($sql, 'pg_stat_replication')) {
                    throw new RuntimeException('permission denied for view (secret-host)');
                }

                return parent::rows($connection, $sql);
            }
        });

        $response = $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.primary.available', true)
            ->assertJsonPath('data.archiving.available', false)
            ->assertJsonPath('data.archiving.reason', 'error')
            ->assertJsonPath('data.archiving.healthy', null)
            ->assertJsonPath('data.archiving.restorable_until', null)
            ->assertJsonPath('data.replicas.available', false)
            ->assertJsonPath('data.replicas.items', []);

        $this->assertStringNotContainsString('secret-host', $response->getContent());
    }

    public function test_every_probe_failing_still_answers(): void
    {
        $this->signIn('admin');
        $this->app->bind(DatabaseStatusController::class, fn () => new class extends DatabaseStatusController
        {
            protected function rows(?string $connection, string $sql): array
            {
                throw new RuntimeException('down');
            }
        });

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.primary.available', false)
            ->assertJsonPath('data.primary.version', null)
            ->assertJsonPath('data.archiving.available', false)
            ->assertJsonPath('data.replicas.available', false);
    }

    public function test_the_restore_help_is_the_real_command_and_no_secret_is_sent(): void
    {
        $this->signIn('admin');
        config(['database.connections.pgsql_read.password' => 'never-shown-password']);

        $response = $this->getJson(self::URL)->assertOk();
        $restore = $response->json('data.restore');

        $this->assertFileExists(base_path('../../'.$restore['script']));
        $this->assertMatchesRegularExpression(
            '/^docker compose run --rm --entrypoint restore-pitr\.sh postgres "\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\+00"$/',
            $restore['command'],
        );
        $this->assertSame($restore['command'], $restore['steps'][1]);
        $this->assertCount(3, $restore['steps']);
        $this->assertStringNotContainsString('never-shown-password', $response->getContent());
        $this->assertStringNotContainsString('archive-push', $response->getContent());
    }

    public function test_only_an_administrator_reads_it(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();

        $this->signIn('user');
        $this->getJson(self::URL)->assertForbidden();
    }

    private function signIn(string $role): User
    {
        Role::findOrCreate($role, 'api');
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
