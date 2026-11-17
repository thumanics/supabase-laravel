<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Rest\Replica\ReadReplica;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Database: the remote (S3) storages of the backups and the
 * restore to a point in time. The API only writes rows the backup companion
 * of the database stack picks up; what is checked here is who may write
 * them, what they must look like, which pgBackRest repository each storage
 * gets, and that a secret is stored encrypted and never comes back.
 */
class DatabaseBackupTest extends AuthTestCase
{
    private const STATUS = '/api/studio/database/status';

    private const REMOTES = '/api/studio/database/remotes';

    private const RESTORE = '/api/studio/database/restore';

    private const MIGRATION = 'migrations/2026_11_18_100000_create_backup_remotes_table.php';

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
            ])
            ->assertJsonPath('data.remotes', [
                'available' => true,
                'reason' => null,
                'total' => 0,
                'ok' => 0,
                'error' => 0,
                'pending' => 0,
                'disabled' => 0,
                'key_configured' => false,
            ])
            ->assertJsonMissingPath('data.remote')
            ->assertJsonPath('data.restore_requests', ['enabled' => false, 'available' => true, 'reason' => null, 'items' => []])
            ->assertJsonPath('data.primary.available', true);

        $this->readRemotes()->assertOk()->assertExactJson(['data' => [
            'available' => true,
            'reason' => null,
            'key_configured' => false,
            'max' => 8,
            'items' => [],
        ]]);
    }

    public function test_the_status_names_the_repositories_after_the_storages(): void
    {
        $this->actAs('admin');
        $this->postRemote($this->remote(['name' => 'Offsite A']))->assertCreated()->assertJsonPath('data.repo_key', 2);
        $this->postRemote($this->remote(['name' => 'Offsite B', 's3_bucket' => 'second-backups']))->assertCreated()->assertJsonPath('data.repo_key', 3);
        DB::table('backup_remotes')->where('repo_key', 2)->update(['state' => 'ok', 'checked_at' => now()]);
        DB::table('backup_remotes')->where('repo_key', 3)->update(['state' => 'error', 'error' => 'unable to list bucket', 'checked_at' => now()]);

        $this->report([
            ['label' => '20261110-020000F', 'type' => 'full', 'start' => strtotime('2026-11-10 02:00:00 UTC'), 'stop' => strtotime('2026-11-10 02:10:00 UTC'), 'size' => 52428800, 'repo' => 1],
            ['label' => '20261110-020000F_20261111-020000I', 'type' => 'incr', 'start' => strtotime('2026-11-11 02:00:00 UTC'), 'stop' => strtotime('2026-11-11 02:01:00 UTC'), 'size' => 52430000, 'repo' => 1],
            ['label' => '20261112-030000F', 'type' => 'full', 'start' => strtotime('2026-11-12 03:00:00 UTC'), 'stop' => strtotime('2026-11-12 03:10:00 UTC'), 'size' => 52440000, 'repo' => 2],
            // A storage that was removed since: its backups are still reported.
            ['label' => '20261109-030000F', 'type' => 'full', 'start' => strtotime('2026-11-09 03:00:00 UTC'), 'stop' => strtotime('2026-11-09 03:10:00 UTC'), 'size' => 1, 'repo' => 5],
        ], [2 => null, 3 => 'unable to list bucket']);

        $response = $this->readStatus()->assertOk()
            ->assertJsonPath('data.backups.available', true)
            ->assertJsonPath('data.backups.reason', null)
            ->assertJsonPath('data.backups.restorable_from', '2026-11-09T03:10:00Z')
            ->assertJsonMissingPath('data.backups.remote_state')
            ->assertJsonMissingPath('data.backups.remote_error')
            ->assertJsonMissingPath('data.backups.remote_checked_at')
            ->assertJsonPath('data.backups.repositories', [
                ['key' => 1, 'name' => 'local', 'remote' => false, 'ok' => true, 'message' => 'ok'],
                ['key' => 2, 'name' => 'Offsite A', 'remote' => true, 'ok' => true, 'message' => 'ok'],
                ['key' => 3, 'name' => 'Offsite B', 'remote' => true, 'ok' => false, 'message' => 'unable to list bucket'],
            ])
            ->assertJsonCount(4, 'data.backups.items')
            // The most recent first.
            ->assertJsonPath('data.backups.items.0', [
                'label' => '20261112-030000F',
                'type' => 'full',
                'started_at' => '2026-11-12T03:00:00Z',
                'stopped_at' => '2026-11-12T03:10:00Z',
                'size' => 52440000,
                'repository' => ['key' => 2, 'name' => 'Offsite A', 'remote' => true],
            ])
            ->assertJsonPath('data.backups.items.2.repository', ['key' => 1, 'name' => 'local', 'remote' => false])
            ->assertJsonPath('data.backups.items.2.type', 'full')
            ->assertJsonPath('data.backups.items.3.repository', ['key' => 5, 'name' => null, 'remote' => true])
            ->assertJsonPath('data.remotes', [
                'available' => true,
                'reason' => null,
                'total' => 2,
                'ok' => 1,
                'error' => 1,
                'pending' => 0,
                'disabled' => 0,
                'key_configured' => true,
            ]);

        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $response->json('data.backups.checked_at'));
    }

    public function test_a_report_without_backups_is_available_and_empty(): void
    {
        $this->actAs('admin');
        // The former columns of the single remote are no longer read.
        DB::table('backup_status')->insert(['id' => 1, 'checked_at' => now(), 'info' => null, 'remote_state' => 'error', 'remote_error' => 'old']);

        $status = $this->readStatus()->assertOk()
            ->assertJsonPath('data.backups.available', true)
            ->assertJsonPath('data.backups.items', [])
            ->assertJsonPath('data.backups.repositories', [])
            ->assertJsonPath('data.backups.restorable_from', null)
            ->assertJsonPath('data.remotes.total', 0);

        $this->assertStringNotContainsString('remote_state', (string) $status->getContent());
    }

    public function test_only_an_administrator_reads_and_writes(): void
    {
        $this->readRemotes()->assertUnauthorized();
        $this->postRemote($this->remote())->assertUnauthorized();
        $this->putRemote(1, ['enabled' => false])->assertUnauthorized();
        $this->deleteRemote(1)->assertUnauthorized();
        $this->askRestore('2026-11-11T00:00:00Z')->assertUnauthorized();

        $id = $this->storedRemote();
        $this->actAs('user');
        $this->report([['label' => 'F', 'type' => 'full', 'start' => 1, 'stop' => 2, 'size' => 1, 'repo' => 1]]);

        $this->readRemotes()->assertForbidden();
        $this->postRemote($this->remote())->assertForbidden();
        $this->putRemote($id, ['enabled' => false])->assertForbidden();
        $this->deleteRemote($id)->assertForbidden();
        $this->askRestore('2026-11-11T00:00:00Z')->assertForbidden();

        $this->assertSame(1, DB::table('backup_remotes')->where('enabled', true)->count());
        $this->assertSame(0, DB::table('database_restore_requests')->count());
    }

    public function test_every_write_needs_a_recent_authentication(): void
    {
        $this->actAs('admin');
        $id = $this->storedRemote();
        $this->report([['label' => 'F', 'type' => 'full', 'start' => now()->subDays(3)->getTimestamp(), 'stop' => now()->subDays(3)->getTimestamp(), 'size' => 1, 'repo' => 1]]);

        $this->travel(10)->minutes();
        $target = now()->subHour()->utc()->format('Y-m-d\TH:i:s\Z');

        $this->readStatus()->assertOk();
        $this->readRemotes()->assertOk();
        $this->postRemote($this->remote())->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->putRemote($id, ['enabled' => false])->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->deleteRemote($id)->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->askRestore($target)->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->assertSame(1, DB::table('backup_remotes')->where('enabled', true)->count());
        $this->assertSame(0, DB::table('database_restore_requests')->count());

        $this->send($this->device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->postRemote($this->numbered(2))->assertCreated()->assertJsonPath('data.repo_key', 3);
        Cache::forget(ReadReplica::DOWN_KEY);
        $this->askRestore($target)->assertCreated();
        $this->assertTrue(Cache::has(ReadReplica::DOWN_KEY), 'reads leave the replica while it is rebuilt');
    }

    public function test_the_secret_is_stored_encrypted_and_never_returned(): void
    {
        $admin = $this->actAs('admin');

        $response = $this->postRemote($this->remote(['name' => '  Offsite A ', 's3_endpoint' => 'S3.Example.com:9000']))->assertCreated()
            ->assertJsonPath('data.name', 'Offsite A')
            ->assertJsonPath('data.repo_key', 2)
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.s3_endpoint', 's3.example.com:9000')
            ->assertJsonPath('data.s3_region', 'eu-west-1')
            ->assertJsonPath('data.s3_bucket', 'my-backups')
            ->assertJsonPath('data.s3_path', '/pgbackrest/prod')
            ->assertJsonPath('data.s3_uri_style', 'path')
            ->assertJsonPath('data.s3_key_id', 'AKIAIOSFODNN7EXAMPLE')
            ->assertJsonPath('data.verify_tls', false)
            ->assertJsonPath('data.retention_full', 4)
            ->assertJsonPath('data.state', 'pending')
            ->assertJsonPath('data.error', null)
            ->assertJsonPath('data.checked_at', null)
            ->assertJsonMissingPath('data.has_secret');
        $id = (int) $response->json('data.id');

        $this->assertNotNull($response->json('data.updated_at'));
        $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
        $this->assertStringNotContainsString('s3_secret', (string) $response->getContent());

        $list = $this->readRemotes()->assertOk()
            ->assertJsonPath('data.key_configured', true)
            ->assertJsonPath('data.max', 8)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $id)
            ->assertJsonPath('data.items.0.s3_bucket', 'my-backups');
        $status = $this->readStatus()->assertOk()->assertJsonPath('data.remotes.total', 1)->assertJsonPath('data.remotes.pending', 1);
        foreach ([$list, $status] as $read) {
            $this->assertStringNotContainsString(self::SECRET, (string) $read->getContent());
            $this->assertStringNotContainsString('secret', (string) $read->getContent());
        }

        // A pgcrypto ciphertext, which the key of the database stack opens.
        $row = DB::selectOne(
            "select updated_by, encode(s3_secret, 'escape') as raw, pgp_sym_decrypt(s3_secret, ?) as clear from backup_remotes where id = ?",
            [self::KEY, $id],
        );
        $this->assertSame(self::SECRET, $row->clear);
        $this->assertStringNotContainsString(self::SECRET, (string) $row->raw);
        $this->assertSame($admin->id, (int) $row->updated_by);

        // Logged, without the secret.
        $logged = Activity::query()->where('log_name', 'studio')->where('event', 'database.remote.created')->get();
        $this->assertCount(1, $logged);
        $this->assertSame($id, $logged[0]->properties['remote']);
        $this->assertSame('my-backups', $logged[0]->properties['settings']['s3_bucket']);
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($logged->toArray()));
        $this->assertStringNotContainsString('s3_secret', (string) json_encode($logged->toArray()));
    }

    public function test_an_empty_secret_and_the_fields_left_out_keep_what_is_stored(): void
    {
        $this->actAs('admin');
        $id = $this->storedRemote();

        $this->putRemote($id, ['s3_secret' => '', 's3_bucket' => 'other-bucket'])->assertOk()
            ->assertJsonPath('data.s3_bucket', 'other-bucket')
            ->assertJsonPath('data.name', 'Offsite')
            ->assertJsonPath('data.s3_path', '/pgbackrest/prod')
            ->assertJsonPath('data.repo_key', 2);
        $this->assertSame(self::SECRET, $this->storedSecret($id));

        $this->putRemote($id, ['retention_full' => 7, 'name' => 'Renamed'])->assertOk()
            ->assertJsonPath('data.retention_full', 7)
            ->assertJsonPath('data.name', 'Renamed')
            ->assertJsonPath('data.s3_bucket', 'other-bucket')
            ->assertJsonPath('data.enabled', true);
        $this->assertSame(self::SECRET, $this->storedSecret($id));

        $this->putRemote($id, ['s3_secret' => 'another-secret'])->assertOk()->assertJsonMissingPath('data.s3_secret');
        $this->assertSame('another-secret', $this->storedSecret($id));

        $logged = Activity::query()->where('log_name', 'studio')->where('event', 'database.remote.updated')->orderBy('id')->get();
        $this->assertCount(3, $logged);
        $this->assertFalse($logged[0]->properties['secret_changed']);
        $this->assertTrue($logged[2]->properties['secret_changed']);
        $this->assertStringNotContainsString('another-secret', (string) json_encode($logged->toArray()));

        $this->putRemote($id + 100, ['retention_full' => 3])->assertNotFound();
    }

    public function test_saving_needs_the_key(): void
    {
        $this->actAs('admin');
        $id = $this->storedRemote();
        config(['studio.database.backup_settings_key' => '']);

        $this->postRemote($this->numbered(2))->assertStatus(422)->assertJsonPath('message', __('studio.backup_remote_key_missing', [], 'fr'));
        $this->putRemote($id, ['enabled' => false])->assertStatus(422);
        $this->assertSame(1, DB::table('backup_remotes')->where('enabled', true)->count());
        $this->readRemotes()->assertOk()->assertJsonPath('data.key_configured', false)->assertJsonCount(1, 'data.items');

        // Removing a storage needs no key.
        $this->deleteRemote($id)->assertNoContent();
    }

    public function test_a_new_storage_needs_its_name_every_s3_field_and_a_secret(): void
    {
        $this->actAs('admin');

        $this->postRemote([])->assertStatus(422)
            ->assertJsonValidationErrors(['name', 's3_endpoint', 's3_region', 's3_bucket', 's3_key_id', 's3_secret'])
            ->assertJsonMissingValidationErrors(['enabled', 's3_path', 's3_uri_style', 'verify_tls', 'retention_full']);

        foreach (['name', 's3_endpoint', 's3_region', 's3_bucket', 's3_key_id', 's3_secret'] as $field) {
            $body = $this->remote();
            unset($body[$field]);
            $this->postRemote($body)->assertStatus(422)->assertJsonValidationErrors([$field]);
            $this->postRemote($this->remote([$field => '']))->assertStatus(422)->assertJsonValidationErrors([$field]);
        }
        $this->assertSame(0, DB::table('backup_remotes')->count());

        // The others take the default of their column.
        $this->postRemote(['name' => 'Bare', 's3_endpoint' => 's3.example.com', 's3_region' => 'eu-west-1', 's3_bucket' => 'my-backups', 's3_key_id' => 'AKIA', 's3_secret' => self::SECRET])
            ->assertCreated()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.s3_path', '/pgbackrest')
            ->assertJsonPath('data.s3_uri_style', 'host')
            ->assertJsonPath('data.verify_tls', true)
            ->assertJsonPath('data.retention_full', 2);
    }

    public function test_the_fields_are_validated(): void
    {
        $this->actAs('admin');
        $id = $this->storedRemote();

        $invalid = [
            'name' => ['', "two\nlines", str_repeat('n', 81)],
            's3_endpoint' => ['', 'https://s3.example.com', 's3.example.com/path', 's3 example.com', 's3.example.com:0', 's3.example.com:70000', '-bad.example.com', "s3.example.com\nrepo2-s3-key=x"],
            's3_region' => ['eu west', 'eu.west', "eu\nwest"],
            's3_bucket' => ['ab', 'My-Bucket', 'my_bucket', '-bucket', 'bucket-', 'my..bucket', '192.168.1.10', str_repeat('a', 64)],
            's3_path' => ['pgbackrest', '/a b', '/../etc', '/a//b'],
            's3_uri_style' => ['virtual', ''],
            's3_key_id' => ['', 'with space', "line\nbreak"],
            's3_secret' => ["line\nbreak", str_repeat('a', 1025)],
            'retention_full' => [0, 31, 'many', 2.5],
            'verify_tls' => ['maybe'],
            'enabled' => ['maybe'],
        ];

        foreach ($invalid as $field => $values) {
            foreach ($values as $value) {
                $this->putRemote($id, [$field => $value])->assertStatus(422)->assertJsonValidationErrors([$field]);
            }
        }
        // The same rules hold for a new storage.
        $this->postRemote($this->numbered(2) + [])->assertCreated();
        $this->postRemote(['s3_endpoint' => 'https://s3.example.com', 's3_bucket' => 'My-Bucket', 'retention_full' => 31] + $this->numbered(3))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['s3_endpoint', 's3_bucket', 'retention_full']);
        $this->assertSame(2, DB::table('backup_remotes')->count());

        foreach (['s3.eu-west-1.amazonaws.com', 'minio.internal:9000', '192.168.1.13:9000', 'localhost'] as $endpoint) {
            $this->putRemote($id, ['s3_endpoint' => $endpoint])->assertOk();
        }
        foreach (['abc', 'my.backups-2026', str_repeat('a', 63)] as $bucket) {
            $this->putRemote($id, ['s3_bucket' => $bucket])->assertOk();
        }
        $this->putRemote($id, ['s3_path' => '/', 'retention_full' => 30, 's3_uri_style' => 'host', 'name' => str_repeat('n', 80)])->assertOk();
    }

    public function test_a_storage_gets_the_lowest_free_repository_and_keeps_it(): void
    {
        $this->actAs('admin');

        $first = (int) $this->postRemote($this->numbered(1))->assertCreated()->assertJsonPath('data.repo_key', 2)->json('data.id');
        $second = (int) $this->postRemote($this->numbered(2))->assertCreated()->assertJsonPath('data.repo_key', 3)->json('data.id');
        $this->postRemote($this->numbered(3))->assertCreated()->assertJsonPath('data.repo_key', 4);

        // Changing a storage never moves it; a number sent is ignored.
        $this->putRemote($second, ['name' => 'Renamed', 'repo_key' => 9, 'state' => 'ok'])->assertOk()
            ->assertJsonPath('data.repo_key', 3)
            ->assertJsonPath('data.state', 'pending');

        // Removing the first one frees its number for the next.
        $this->deleteRemote($first)->assertNoContent();
        $this->postRemote($this->numbered(4))->assertCreated()->assertJsonPath('data.repo_key', 2);

        foreach (range(5, 8) as $index) {
            $this->postRemote($this->numbered($index))->assertCreated()->assertJsonPath('data.repo_key', $index);
        }
        $this->postRemote($this->numbered(9))->assertCreated()->assertJsonPath('data.repo_key', 9);

        $this->assertSame(range(2, 9), array_map('intval', DB::table('backup_remotes')->orderBy('repo_key')->pluck('repo_key')->all()));
        $this->assertSame(range(2, 9), array_column($this->readRemotes()->assertOk()->json('data.items'), 'repo_key'));

        // Eight storages: the ninth is refused, with the reason.
        $this->postRemote($this->numbered(10))->assertStatus(422)
            ->assertJsonPath('message', __('studio.backup_remote_limit', ['max' => 8], 'fr'));
        $this->assertSame(8, DB::table('backup_remotes')->count());
    }

    public function test_a_name_and_a_target_are_used_once(): void
    {
        $this->actAs('admin');
        $first = $this->storedRemote();

        $this->postRemote($this->remote(['s3_bucket' => 'other-backups']))->assertStatus(422)
            ->assertJsonValidationErrors(['name' => __('studio.backup_remote_name_taken', [], 'fr')]);

        // The same endpoint, bucket and path, whatever the case of the host.
        $this->postRemote($this->remote(['name' => 'Twin', 's3_endpoint' => 'S3.EXAMPLE.COM']))->assertStatus(422)
            ->assertJsonValidationErrors(['s3_bucket' => __('studio.backup_remote_duplicate', [], 'fr')]);
        // The default path is compared too.
        $bare = $this->remote(['name' => 'Default path', 's3_path' => '/pgbackrest']);
        $this->postRemote($bare)->assertCreated();
        unset($bare['s3_path']);
        $this->postRemote(['name' => 'Default path again'] + $bare)->assertStatus(422)->assertJsonValidationErrors(['s3_bucket']);

        // Another path of the same bucket is another place.
        $second = (int) $this->postRemote($this->remote(['name' => 'Second', 's3_path' => '/pgbackrest/other']))->assertCreated()->json('data.id');

        $this->putRemote($second, ['name' => 'Offsite'])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->putRemote($second, ['s3_path' => '/pgbackrest/prod'])->assertStatus(422)->assertJsonValidationErrors(['s3_bucket']);
        // Its own name and its own target are not a conflict.
        $this->putRemote($first, $this->remote())->assertOk();
        $this->putRemote($second, ['name' => 'Second', 's3_path' => '/pgbackrest/other'])->assertOk();

        $this->assertSame(3, DB::table('backup_remotes')->count());
    }

    public function test_the_state_goes_back_to_pending_when_the_companion_has_something_to_apply(): void
    {
        $this->actAs('admin');
        $id = $this->storedRemote();
        $this->assertSame('pending', DB::table('backup_remotes')->where('id', $id)->value('state'));

        $checked = function (string $state = 'error') use ($id): void {
            DB::table('backup_remotes')->where('id', $id)->update(['state' => $state, 'error' => $state === 'error' ? 'access denied' : null, 'checked_at' => now()]);
        };

        // What the companion wrote is read back as it is.
        $checked();
        $this->readRemotes()->assertOk()
            ->assertJsonPath('data.items.0.state', 'error')
            ->assertJsonPath('data.items.0.error', 'access denied');
        $this->assertNotNull($this->readRemotes()->json('data.items.0.checked_at'));

        // A name, a retention or the same values: nothing to apply again.
        $this->putRemote($id, ['name' => 'Renamed', 'retention_full' => 9])->assertOk()->assertJsonPath('data.state', 'error')->assertJsonPath('data.error', 'access denied');
        $unchanged = $this->remote(['name' => 'Renamed', 'retention_full' => 9]);
        unset($unchanged['s3_secret']);
        $this->putRemote($id, $unchanged)->assertOk()->assertJsonPath('data.state', 'error');

        $changes = [
            ['enabled' => false],
            ['enabled' => true],
            ['s3_endpoint' => 'minio.internal:9000'],
            ['s3_region' => 'us-east-1'],
            ['s3_bucket' => 'other-backups'],
            ['s3_path' => '/elsewhere'],
            ['s3_uri_style' => 'host'],
            ['s3_key_id' => 'ANOTHERKEY'],
            ['s3_secret' => 'another-secret'],
            ['verify_tls' => true],
        ];

        foreach ($changes as $change) {
            $checked();
            $this->putRemote($id, $change)->assertOk()
                ->assertJsonPath('data.state', 'pending')
                ->assertJsonPath('data.error', null);
        }

        $checked('ok');
        $this->readStatus()->assertOk()->assertJsonPath('data.remotes.ok', 1)->assertJsonPath('data.remotes.pending', 0);
        $checked('disabled');
        $this->readStatus()->assertOk()->assertJsonPath('data.remotes.disabled', 1);
        // Anything else than the four states is "not known yet".
        DB::table('backup_remotes')->where('id', $id)->update(['state' => 'whatever']);
        $this->readRemotes()->assertOk()->assertJsonPath('data.items.0.state', 'pending');
    }

    public function test_removing_a_storage_forgets_it_and_its_credentials(): void
    {
        $this->actAs('admin');
        $id = $this->storedRemote();
        $other = (int) $this->postRemote($this->numbered(2))->assertCreated()->json('data.id');

        $this->deleteRemote($id)->assertNoContent();

        $this->assertSame([$other], array_map('intval', DB::table('backup_remotes')->pluck('id')->all()));
        $logged = Activity::query()->where('log_name', 'studio')->where('event', 'database.remote.removed')->get();
        $this->assertCount(1, $logged);
        $this->assertSame('Offsite', $logged[0]->properties['name']);
        $this->assertSame(2, $logged[0]->properties['repo_key']);

        // Nothing left to remove.
        $this->deleteRemote($id)->assertNotFound();
        $this->send($this->device, 'DELETE', self::REMOTES.'/abc')->assertNotFound();
        $this->assertSame(1, DB::table('backup_remotes')->count());
    }

    public function test_the_former_single_remote_endpoints_are_gone(): void
    {
        $this->actAs('admin');

        $this->assertContains($this->send($this->device, 'PUT', '/api/studio/database/remote', $this->remote())->getStatusCode(), [404, 405]);
        $this->assertContains($this->send($this->device, 'DELETE', '/api/studio/database/remote')->getStatusCode(), [404, 405]);
        $this->assertSame(0, DB::table('backup_remotes')->count());
    }

    public function test_the_migration_keeps_the_storage_that_was_set(): void
    {
        $this->assertFalse(Schema::hasTable('backup_remote_settings'));
        $admin = $this->makeUser('admin');

        // Back to the single-row table, as an installation has it before the migration.
        $this->migration()->down();
        $this->assertTrue(Schema::hasTable('backup_remote_settings'));
        $this->assertFalse(Schema::hasTable('backup_remotes'));

        DB::insert(
            'insert into backup_remote_settings (id, enabled, s3_endpoint, s3_region, s3_bucket, s3_path, s3_uri_style, s3_key_id, s3_secret, verify_tls, retention_full, updated_by, updated_at)'
            ." values (1, false, 'minio.internal:9000', 'us-east-1', 'legacy-backups', '/pgbackrest/legacy', 'path', 'LEGACYKEY', pgp_sym_encrypt(?, ?), false, 5, ?, '2026-11-01 08:00:00+00')",
            [self::SECRET, self::KEY, $admin->id],
        );
        $cipher = DB::selectOne("select encode(s3_secret, 'hex') as hex from backup_remote_settings where id = 1")->hex;

        $this->migration()->up();

        $this->assertFalse(Schema::hasTable('backup_remote_settings'));
        $row = DB::selectOne("select *, encode(s3_secret, 'hex') as hex, pgp_sym_decrypt(s3_secret, ?) as clear from backup_remotes", [self::KEY]);
        $this->assertSame('Stockage distant', $row->name);
        $this->assertSame(2, (int) $row->repo_key);
        $this->assertFalse((bool) $row->enabled, 'switched off stays switched off');
        $this->assertSame('minio.internal:9000', $row->s3_endpoint);
        $this->assertSame('us-east-1', $row->s3_region);
        $this->assertSame('legacy-backups', $row->s3_bucket);
        $this->assertSame('/pgbackrest/legacy', $row->s3_path);
        $this->assertSame('path', $row->s3_uri_style);
        $this->assertSame('LEGACYKEY', $row->s3_key_id);
        $this->assertFalse((bool) $row->verify_tls);
        $this->assertSame(5, (int) $row->retention_full);
        $this->assertSame('pending', $row->state);
        $this->assertNull($row->error);
        $this->assertNull($row->checked_at);
        $this->assertSame($admin->id, (int) $row->updated_by);
        // The ciphertext is carried over as it is.
        $this->assertSame($cipher, $row->hex);
        $this->assertSame(self::SECRET, $row->clear);

        // The API then lists it, and the next storage is repository 3.
        $this->device = $this->browserLogin($admin);
        $this->readRemotes()->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.name', 'Stockage distant');
        $this->postRemote($this->remote())->assertCreated()->assertJsonPath('data.repo_key', 3);
    }

    public function test_the_migration_leaves_out_a_remote_that_was_never_set_or_was_removed(): void
    {
        // No row at all.
        $this->migration()->down();
        $this->migration()->up();
        $this->assertSame(0, DB::table('backup_remotes')->count());

        // A draft without an endpoint.
        $this->migration()->down();
        DB::insert("insert into backup_remote_settings (id, enabled, s3_bucket) values (1, false, 'draft-backups')");
        $this->migration()->up();
        $this->assertSame(0, DB::table('backup_remotes')->count());

        // Removed: the endpoint stayed, the credentials were forgotten.
        $this->migration()->down();
        DB::insert("insert into backup_remote_settings (id, enabled, s3_endpoint, s3_region, s3_bucket) values (1, false, 's3.example.com', 'eu-west-1', 'my-backups')");
        $this->migration()->up();
        $this->assertSame(0, DB::table('backup_remotes')->count());
        $this->assertFalse(Schema::hasTable('backup_remote_settings'));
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

    private function readRemotes(): TestResponse
    {
        return $this->send($this->device, 'GET', self::REMOTES);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postRemote(array $body): TestResponse
    {
        return $this->send($this->device, 'POST', self::REMOTES, $body);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function putRemote(int $id, array $body): TestResponse
    {
        return $this->send($this->device, 'PUT', self::REMOTES.'/'.$id, $body);
    }

    private function deleteRemote(int $id): TestResponse
    {
        return $this->send($this->device, 'DELETE', self::REMOTES.'/'.$id);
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
            'name' => 'Offsite',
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

    /**
     * The n-th storage of a test: its own name and its own bucket.
     *
     * @return array<string, mixed>
     */
    private function numbered(int $index): array
    {
        return $this->remote(['name' => 'Offsite '.$index, 's3_bucket' => 'backups-'.$index]);
    }

    /** A storage as the API stores it (repository 2 when it is the first), written without a request. */
    private function storedRemote(): int
    {
        $body = $this->remote();
        unset($body['s3_secret']);

        return (int) DB::selectOne(
            'insert into backup_remotes (name, repo_key, enabled, s3_endpoint, s3_region, s3_bucket, s3_path, s3_uri_style, s3_key_id, verify_tls, retention_full, s3_secret)'
            .' values (:name, 2, :enabled, :s3_endpoint, :s3_region, :s3_bucket, :s3_path, :s3_uri_style, :s3_key_id, :verify_tls, :retention_full, pgp_sym_encrypt(:secret, :key)) returning id',
            ['enabled' => 'true', 'verify_tls' => 'false', 'secret' => self::SECRET, 'key' => self::KEY] + $body,
        )->id;
    }

    private function storedSecret(int $id): string
    {
        return (string) DB::selectOne('select pgp_sym_decrypt(s3_secret, ?) as clear from backup_remotes where id = ?', [self::KEY, $id])->clear;
    }

    private function migration(): object
    {
        return require database_path(self::MIGRATION);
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
     * @param  array<int, string|null>  $remotes  the remote repositories by key, with the error of each (null: fine)
     */
    private function report(array $backups, array $remotes = []): void
    {
        $repositories = [['key' => 1, 'cipher' => 'none', 'status' => ['code' => 0, 'message' => 'ok']]];

        foreach ($remotes as $key => $error) {
            $repositories[] = ['key' => $key, 'cipher' => 'none', 'status' => $error === null ? ['code' => 0, 'message' => 'ok'] : ['code' => 99, 'message' => $error]];
        }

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
            'repo' => $repositories,
        ]];

        DB::table('backup_status')->updateOrInsert(['id' => 1], [
            'checked_at' => now(),
            'info' => json_encode($info),
        ]);
    }
}
