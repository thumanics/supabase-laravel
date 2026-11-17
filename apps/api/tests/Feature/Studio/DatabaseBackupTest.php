<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Rest\Replica\ReadReplica;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Database: the remote (S3) repository of the backups and the
 * restore to a point in time. The API only writes rows the backup companion
 * of the database stack picks up; what is checked here is who may write
 * them, what they must look like, and that the secret is stored encrypted
 * and never comes back.
 */
class DatabaseBackupTest extends AuthTestCase
{
    private const STATUS = '/api/studio/database/status';

    private const REMOTE = '/api/studio/database/remote';

    private const RESTORE = '/api/studio/database/restore';

    private const KEY = 'test-backup-settings-key';

    private const SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';

    /** @var array<string, mixed> the browser of the account under test (a guest at first) */
    private array $device = ['jar' => []];

    protected function setUp(): void
    {
        parent::setUp();

        config(['studio.database.backup_settings_key' => self::KEY, 'studio.database.restore_enabled' => true]);
    }

    public function test_the_status_says_when_nothing_was_reported_yet(): void
    {
        $this->actAs('admin');
        config(['studio.database.backup_settings_key' => '', 'studio.database.restore_enabled' => false]);

        $this->readStatus()
            ->assertOk()
            ->assertJsonPath('data.backups', [
                'available' => false,
                'reason' => 'no_report',
                'checked_at' => null,
                'items' => [],
                'repositories' => [],
                'restorable_from' => null,
                'remote_state' => null,
                'remote_error' => null,
                'remote_checked_at' => null,
            ])
            ->assertJsonPath('data.remote', [
                'available' => true,
                'reason' => null,
                'enabled' => false,
                's3_endpoint' => null,
                's3_region' => null,
                's3_bucket' => null,
                's3_path' => '/pgbackrest',
                's3_uri_style' => 'host',
                's3_key_id' => null,
                'verify_tls' => true,
                'retention_full' => 2,
                'has_secret' => false,
                'updated_at' => null,
                'key_configured' => false,
            ])
            ->assertJsonPath('data.restore_requests', ['enabled' => false, 'available' => true, 'reason' => null, 'items' => []])
            ->assertJsonPath('data.primary.available', true);
    }

    public function test_the_status_normalises_the_report_of_the_companion(): void
    {
        $this->actAs('admin');
        $this->report([
            ['label' => '20261110-020000F', 'type' => 'full', 'start' => strtotime('2026-11-10 02:00:00 UTC'), 'stop' => strtotime('2026-11-10 02:10:00 UTC'), 'size' => 52428800, 'repo' => 1],
            ['label' => '20261110-020000F_20261111-020000I', 'type' => 'incr', 'start' => strtotime('2026-11-11 02:00:00 UTC'), 'stop' => strtotime('2026-11-11 02:01:00 UTC'), 'size' => 52430000, 'repo' => 1],
            ['label' => '20261112-030000F', 'type' => 'full', 'start' => strtotime('2026-11-12 03:00:00 UTC'), 'stop' => strtotime('2026-11-12 03:10:00 UTC'), 'size' => 52440000, 'repo' => 2],
        ], remoteState: 'error', remoteError: 'unable to list bucket');

        $response = $this->readStatus()->assertOk()
            ->assertJsonPath('data.backups.available', true)
            ->assertJsonPath('data.backups.reason', null)
            ->assertJsonPath('data.backups.restorable_from', '2026-11-10T02:10:00Z')
            ->assertJsonPath('data.backups.remote_state', 'error')
            ->assertJsonPath('data.backups.remote_error', 'unable to list bucket')
            ->assertJsonPath('data.backups.repositories', [
                ['key' => 1, 'name' => 'local', 'ok' => true, 'message' => 'ok'],
                ['key' => 2, 'name' => 'remote', 'ok' => false, 'message' => 'unable to list bucket'],
            ])
            ->assertJsonCount(3, 'data.backups.items')
            // The most recent first.
            ->assertJsonPath('data.backups.items.0', [
                'label' => '20261112-030000F',
                'type' => 'full',
                'started_at' => '2026-11-12T03:00:00Z',
                'stopped_at' => '2026-11-12T03:10:00Z',
                'size' => 52440000,
                'repository' => 'remote',
            ])
            ->assertJsonPath('data.backups.items.2.repository', 'local')
            ->assertJsonPath('data.backups.items.2.type', 'full');

        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $response->json('data.backups.checked_at'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $response->json('data.backups.remote_checked_at'));
    }

    public function test_a_report_without_backups_is_available_and_empty(): void
    {
        $this->actAs('admin');
        DB::table('backup_status')->insert(['id' => 1, 'checked_at' => now(), 'info' => null, 'remote_state' => 'disabled']);

        $this->readStatus()->assertOk()
            ->assertJsonPath('data.backups.available', true)
            ->assertJsonPath('data.backups.items', [])
            ->assertJsonPath('data.backups.repositories', [])
            ->assertJsonPath('data.backups.restorable_from', null)
            ->assertJsonPath('data.backups.remote_state', 'disabled');
    }

    public function test_only_an_administrator_writes(): void
    {
        $this->putRemote($this->remote())->assertUnauthorized();
        $this->deleteRemote()->assertUnauthorized();
        $this->askRestore('2026-11-11T00:00:00Z')->assertUnauthorized();

        $this->actAs('user');
        $this->report([['label' => 'F', 'type' => 'full', 'start' => 1, 'stop' => 2, 'size' => 1, 'repo' => 1]]);

        $this->putRemote($this->remote())->assertForbidden();
        $this->deleteRemote()->assertForbidden();
        $this->askRestore('2026-11-11T00:00:00Z')->assertForbidden();

        $this->assertSame(0, DB::table('backup_remote_settings')->count());
        $this->assertSame(0, DB::table('database_restore_requests')->count());
    }

    public function test_every_write_needs_a_recent_authentication(): void
    {
        $this->actAs('admin');
        $this->report([['label' => 'F', 'type' => 'full', 'start' => now()->subDays(3)->getTimestamp(), 'stop' => now()->subDays(3)->getTimestamp(), 'size' => 1, 'repo' => 1]]);

        $this->travel(10)->minutes();
        $target = now()->subHour()->utc()->format('Y-m-d\TH:i:s\Z');

        $this->readStatus()->assertOk();
        $this->putRemote($this->remote())->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->deleteRemote()->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->askRestore($target)->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->assertSame(0, DB::table('backup_remote_settings')->count());
        $this->assertSame(0, DB::table('database_restore_requests')->count());

        $this->send($this->device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->putRemote($this->remote())->assertOk();
        Cache::forget(ReadReplica::DOWN_KEY);
        $this->askRestore($target)->assertCreated();
        $this->assertTrue(Cache::has(ReadReplica::DOWN_KEY), 'reads leave the replica while it is rebuilt');
    }

    public function test_the_secret_is_stored_encrypted_and_never_returned(): void
    {
        $admin = $this->actAs('admin');

        $response = $this->putRemote($this->remote(['s3_endpoint' => 'S3.Example.com:9000']))->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.s3_endpoint', 's3.example.com:9000')
            ->assertJsonPath('data.s3_region', 'eu-west-1')
            ->assertJsonPath('data.s3_bucket', 'my-backups')
            ->assertJsonPath('data.s3_path', '/pgbackrest/prod')
            ->assertJsonPath('data.s3_uri_style', 'path')
            ->assertJsonPath('data.s3_key_id', 'AKIAIOSFODNN7EXAMPLE')
            ->assertJsonPath('data.verify_tls', false)
            ->assertJsonPath('data.retention_full', 4)
            ->assertJsonPath('data.has_secret', true)
            ->assertJsonPath('data.key_configured', true);

        $this->assertNotNull($response->json('data.updated_at'));
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $this->assertStringNotContainsString('s3_secret', $response->getContent());

        $status = $this->readStatus()->assertOk()->assertJsonPath('data.remote.has_secret', true)->assertJsonPath('data.remote.s3_bucket', 'my-backups');
        $this->assertStringNotContainsString(self::SECRET, $status->getContent());
        $this->assertStringNotContainsString('s3_secret', $status->getContent());

        // A pgcrypto ciphertext, which the key of the database stack opens.
        $row = DB::selectOne(
            "select updated_by, encode(s3_secret, 'escape') as raw, pgp_sym_decrypt(s3_secret, ?) as clear from backup_remote_settings where id = 1",
            [self::KEY],
        );
        $this->assertSame(self::SECRET, $row->clear);
        $this->assertStringNotContainsString(self::SECRET, (string) $row->raw);
        $this->assertSame($admin->id, (int) $row->updated_by);

        // Logged, without the secret.
        $logged = Activity::query()->where('log_name', 'studio')->where('event', 'database.remote.updated')->get();
        $this->assertCount(1, $logged);
        $this->assertSame('my-backups', $logged[0]->properties['settings']['s3_bucket']);
        $this->assertTrue($logged[0]->properties['secret_changed']);
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($logged->toArray()));
    }

    public function test_an_empty_secret_keeps_the_stored_one(): void
    {
        $this->actAs('admin');
        $this->putRemote($this->remote())->assertOk();

        $this->putRemote($this->remote(['s3_secret' => '', 's3_bucket' => 'other-bucket']))->assertOk()
            ->assertJsonPath('data.s3_bucket', 'other-bucket')
            ->assertJsonPath('data.has_secret', true);
        $this->assertSame(self::SECRET, $this->storedSecret());

        $body = $this->remote(['retention_full' => 7]);
        unset($body['s3_secret'], $body['s3_path']);
        $this->putRemote($body)->assertOk()
            ->assertJsonPath('data.retention_full', 7)
            // A field left out keeps what is stored.
            ->assertJsonPath('data.s3_path', '/pgbackrest/prod');
        $this->assertSame(self::SECRET, $this->storedSecret());

        $this->putRemote($this->remote(['s3_secret' => 'another-secret']))->assertOk();
        $this->assertSame('another-secret', $this->storedSecret());
    }

    public function test_saving_needs_the_key(): void
    {
        $this->actAs('admin');
        config(['studio.database.backup_settings_key' => '']);

        $this->putRemote($this->remote())->assertStatus(422)->assertJsonPath('message', __('studio.backup_remote_key_missing', [], 'fr'));
        $this->putRemote(['enabled' => false])->assertStatus(422);
        $this->assertSame(0, DB::table('backup_remote_settings')->count());
    }

    public function test_switched_on_every_field_and_a_secret_are_needed(): void
    {
        $this->actAs('admin');

        $this->putRemote(['enabled' => true])->assertStatus(422)
            ->assertJsonValidationErrors(['s3_endpoint', 's3_region', 's3_bucket', 's3_key_id', 's3_secret']);
        $this->putRemote([])->assertStatus(422)->assertJsonValidationErrors(['enabled']);

        $body = $this->remote();
        unset($body['s3_secret']);
        $this->putRemote($body)->assertStatus(422)->assertJsonValidationErrors(['s3_secret']);
        $this->assertSame(0, DB::table('backup_remote_settings')->count());

        // Switched off, a draft may be saved without them.
        $this->putRemote(['enabled' => false, 's3_bucket' => 'my-backups'])->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.s3_bucket', 'my-backups')
            ->assertJsonPath('data.s3_path', '/pgbackrest')
            ->assertJsonPath('data.has_secret', false);
    }

    public function test_the_fields_are_validated(): void
    {
        $this->actAs('admin');

        $invalid = [
            's3_endpoint' => ['https://s3.example.com', 's3.example.com/path', 's3 example.com', 's3.example.com:0', 's3.example.com:70000', '-bad.example.com', "s3.example.com\nrepo2-s3-key=x"],
            's3_region' => ['eu west', 'eu.west', "eu\nwest"],
            's3_bucket' => ['ab', 'My-Bucket', 'my_bucket', '-bucket', 'bucket-', 'my..bucket', '192.168.1.10', str_repeat('a', 64)],
            's3_path' => ['pgbackrest', '/a b', '/../etc', '/a//b'],
            's3_uri_style' => ['virtual', ''],
            's3_key_id' => ['with space', "line\nbreak"],
            's3_secret' => ["line\nbreak", str_repeat('a', 1025)],
            'retention_full' => [0, 31, 'many', 2.5],
            'verify_tls' => ['maybe'],
            'enabled' => ['maybe'],
        ];

        foreach ($invalid as $field => $values) {
            foreach ($values as $value) {
                $this->putRemote($this->remote([$field => $value]))
                    ->assertStatus(422)
                    ->assertJsonValidationErrors([$field]);
            }
        }

        foreach (['s3.eu-west-1.amazonaws.com', 'minio.internal:9000', '192.168.1.13:9000', 'localhost'] as $endpoint) {
            $this->putRemote($this->remote(['s3_endpoint' => $endpoint]))->assertOk();
        }
        foreach (['abc', 'my.backups-2026', str_repeat('a', 63)] as $bucket) {
            $this->putRemote($this->remote(['s3_bucket' => $bucket]))->assertOk();
        }
        $this->putRemote($this->remote(['s3_path' => '/', 'retention_full' => 30, 's3_uri_style' => 'host']))->assertOk();
    }

    public function test_removing_switches_off_and_forgets_the_credentials(): void
    {
        $this->actAs('admin');
        $this->putRemote($this->remote())->assertOk();

        $this->deleteRemote()->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.s3_key_id', null)
            ->assertJsonPath('data.has_secret', false)
            ->assertJsonPath('data.s3_bucket', 'my-backups');

        $row = DB::table('backup_remote_settings')->where('id', 1)->sole();
        $this->assertFalse((bool) $row->enabled);
        $this->assertNull($row->s3_key_id);
        $this->assertNull($row->s3_secret);
        $this->assertSame(1, Activity::query()->where('log_name', 'studio')->where('event', 'database.remote.removed')->count());

        // Nothing stored: nothing to do, still answered.
        DB::table('backup_remote_settings')->delete();
        $this->deleteRemote()->assertOk()->assertJsonPath('data.has_secret', false);
        $this->assertSame(0, DB::table('backup_remote_settings')->count());
    }

    public function test_a_restore_is_refused_unless_switched_on(): void
    {
        $this->actAs('admin');
        $this->reportFullBackup();
        config(['studio.database.restore_enabled' => false]);

        $this->askRestore($this->ago(60))
            ->assertStatus(403)
            ->assertJsonPath('message', __('studio.database_restore_disabled', [], 'fr'));
        // Refused before the body is looked at.
        $this->send($this->device, 'POST', self::RESTORE, [])->assertStatus(403);
        $this->readStatus()->assertJsonPath('data.restore_requests.enabled', false);
        $this->assertSame(0, DB::table('database_restore_requests')->count());
    }

    public function test_a_restore_needs_the_word_and_an_instant_the_backups_reach(): void
    {
        $this->actAs('admin');

        // No report yet: nothing is known to be restorable.
        $this->askRestore($this->ago(60))->assertStatus(422)->assertJsonValidationErrors(['target']);

        $this->reportFullBackup();

        $this->askRestore($this->ago(60), 'restore')->assertStatus(422)->assertJsonValidationErrors(['confirm']);
        $this->askRestore($this->ago(60), '')->assertStatus(422)->assertJsonValidationErrors(['confirm']);
        $this->askRestore($this->ago(-60))->assertStatus(422)->assertJsonValidationErrors(['target']);
        // Older than the end of the oldest full backup (two days ago).
        $this->askRestore($this->ago(3 * 24 * 60))->assertStatus(422)->assertJsonValidationErrors(['target']);
        foreach (['yesterday', '2026-11-17 10:00:00', '2026-11-17T10:00:00', '17/11/2026', ''] as $target) {
            $this->askRestore($target)->assertStatus(422)->assertJsonValidationErrors(['target']);
        }

        // An incremental backup does not move the oldest restorable instant.
        $this->assertSame(0, DB::table('database_restore_requests')->count());
    }

    public function test_a_restore_is_filed_and_only_one_at_a_time(): void
    {
        $admin = $this->actAs('admin');
        $this->reportFullBackup();
        $target = $this->ago(90);

        $created = $this->askRestore($target)->assertCreated()
            ->assertJsonPath('data.target', $target)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.message', null)
            ->assertJsonPath('data.requested_by', $admin->id)
            ->assertJsonPath('data.finished_at', null)
            ->assertJsonStructure(['data' => ['id', 'target', 'status', 'message', 'requested_by', 'requested_at', 'finished_at']]);
        $id = $created->json('data.id');

        $this->assertDatabaseHas('database_restore_requests', ['id' => $id, 'status' => 'pending', 'requested_by' => $admin->id]);
        $this->assertSame(1, Activity::query()->where('log_name', 'studio')->where('event', 'database.restore.requested')->count());

        $this->askRestore($this->ago(30))->assertStatus(409);
        DB::table('database_restore_requests')->where('id', $id)->update(['status' => 'accepted']);
        $this->askRestore($this->ago(30))->assertStatus(409);
        $this->assertSame(1, DB::table('database_restore_requests')->count());

        $this->readStatus()->assertOk()
            ->assertJsonPath('data.restore_requests.enabled', true)
            ->assertJsonCount(1, 'data.restore_requests.items')
            ->assertJsonPath('data.restore_requests.items.0.id', $id)
            ->assertJsonPath('data.restore_requests.items.0.status', 'accepted');

        // Once the companion is done, another one may be asked; an offset
        // other than Z is the same instant.
        DB::table('database_restore_requests')->where('id', $id)->update(['status' => 'failed', 'message' => 'boom', 'finished_at' => now()]);
        $instant = now()->subMinutes(30);
        $this->askRestore($instant->copy()->setTimezone('+02:00')->format('Y-m-d\TH:i:sP'))
            ->assertCreated()
            ->assertJsonPath('data.target', $instant->copy()->utc()->format('Y-m-d\TH:i:s\Z'));
    }

    public function test_the_status_lists_the_five_latest_requests(): void
    {
        $this->actAs('admin');
        foreach (range(1, 7) as $index) {
            DB::table('database_restore_requests')->insert([
                'id' => sprintf('00000000-0000-4000-8000-%012d', $index),
                'target' => now()->subDays(1),
                'requested_at' => now()->subMinutes(10 - $index),
                'status' => 'completed',
                'finished_at' => now(),
            ]);
        }

        $items = $this->readStatus()->assertOk()->assertJsonCount(5, 'data.restore_requests.items')->json('data.restore_requests.items');

        $this->assertSame('00000000-0000-4000-8000-000000000007', $items[0]['id']);
        $this->assertSame('00000000-0000-4000-8000-000000000003', $items[4]['id']);
        $this->assertSame('completed', $items[0]['status']);
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }

    private function readStatus(): TestResponse
    {
        return $this->send($this->device, 'GET', self::STATUS);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function putRemote(array $body): TestResponse
    {
        return $this->send($this->device, 'PUT', self::REMOTE, $body);
    }

    private function deleteRemote(): TestResponse
    {
        return $this->send($this->device, 'DELETE', self::REMOTE);
    }

    private function askRestore(string $target, string $confirm = 'RESTORE'): TestResponse
    {
        return $this->send($this->device, 'POST', self::RESTORE, ['target' => $target, 'confirm' => $confirm]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function remote(array $overrides = []): array
    {
        return $overrides + [
            'enabled' => true,
            's3_endpoint' => 's3.example.com',
            's3_region' => 'eu-west-1',
            's3_bucket' => 'my-backups',
            's3_path' => '/pgbackrest/prod',
            's3_uri_style' => 'path',
            's3_key_id' => 'AKIAIOSFODNN7EXAMPLE',
            's3_secret' => self::SECRET,
            'verify_tls' => false,
            'retention_full' => 4,
        ];
    }

    private function storedSecret(): string
    {
        return (string) DB::selectOne('select pgp_sym_decrypt(s3_secret, ?) as clear from backup_remote_settings where id = 1', [self::KEY])->clear;
    }

    /** "minutes ago" as the Studio sends an instant. */
    private function ago(int $minutes): string
    {
        return now()->subMinutes($minutes)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** A full backup that ended two days ago, and an incremental one of yesterday. */
    private function reportFullBackup(): void
    {
        $this->report([
            ['label' => 'F', 'type' => 'full', 'start' => now()->subDays(2)->subMinutes(5)->getTimestamp(), 'stop' => now()->subDays(2)->getTimestamp(), 'size' => 1, 'repo' => 1],
            ['label' => 'F_I', 'type' => 'incr', 'start' => now()->subDay()->getTimestamp(), 'stop' => now()->subDay()->getTimestamp(), 'size' => 1, 'repo' => 1],
        ]);
    }

    /**
     * What the companion writes: the output of `pgbackrest info --output=json`.
     *
     * @param  list<array{label: string, type: string, start: int, stop: int, size: int, repo: int}>  $backups
     */
    private function report(array $backups, string $remoteState = 'ok', ?string $remoteError = null): void
    {
        $info = [[
            'name' => 'main',
            'status' => ['code' => 0, 'message' => 'ok'],
            'archive' => [['id' => '17-1', 'min' => '000000010000000000000001', 'max' => '00000001000000000000002A', 'database' => ['id' => 1, 'repo-key' => 1]]],
            'backup' => array_map(static fn (array $backup): array => [
                'label' => $backup['label'],
                'type' => $backup['type'],
                'timestamp' => ['start' => $backup['start'], 'stop' => $backup['stop']],
                'info' => ['size' => $backup['size'], 'delta' => $backup['size'], 'repository' => ['delta' => 1024]],
                'database' => ['id' => 1, 'repo-key' => $backup['repo']],
            ], $backups),
            'repo' => [
                ['key' => 1, 'cipher' => 'none', 'status' => ['code' => 0, 'message' => 'ok']],
                ['key' => 2, 'cipher' => 'none', 'status' => $remoteError === null ? ['code' => 0, 'message' => 'ok'] : ['code' => 99, 'message' => $remoteError]],
            ],
        ]];

        DB::table('backup_status')->updateOrInsert(['id' => 1], [
            'checked_at' => now(),
            'info' => json_encode($info),
            'remote_state' => $remoteState,
            'remote_error' => $remoteError,
            'remote_checked_at' => now(),
        ]);
    }
}
