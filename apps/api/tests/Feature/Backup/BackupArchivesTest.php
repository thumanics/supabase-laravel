<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * /api/backup/archives: the archives of the backup disk for the Studio.
 * Administrators only; a download goes through a temporary signed link and
 * only ever serves a file of the listing (no path traversal).
 */
class BackupArchivesTest extends TestCase
{
    use RefreshDatabase;

    private const DISK = 'backup-archives-tests';

    private const DIRECTORY = 'studio-backup';

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin', 'api');
        Role::findOrCreate('user', 'api');

        Storage::fake(self::DISK);
        config([
            'backup.backup.name' => self::DIRECTORY,
            'backup.backup.destination.disks' => [self::DISK],
            'backup.schedule.run_at' => '04:15',
        ]);

        $disk = Storage::disk(self::DISK);
        $disk->put(self::DIRECTORY.'/2026-11-09-02-00-00.zip', 'older');
        $disk->put(self::DIRECTORY.'/2026-11-10-02-00-00.zip', 'newer archive');
        $disk->put(self::DIRECTORY.'/notes.txt', 'not an archive');
        $disk->put('secret.zip', 'outside the backup folder');
        touch($disk->path(self::DIRECTORY.'/2026-11-09-02-00-00.zip'), 1_794_189_600);
        touch($disk->path(self::DIRECTORY.'/2026-11-10-02-00-00.zip'), 1_794_276_000);
    }

    public function test_a_guest_is_refused(): void
    {
        $this->getJson('/api/backup/archives')->assertUnauthorized();
        $this->postJson('/api/backup/archives/2026-11-10-02-00-00.zip/link')->assertUnauthorized();
    }

    public function test_a_member_is_refused(): void
    {
        Sanctum::actingAs($this->makeUser('user'));

        $this->getJson('/api/backup/archives')->assertForbidden();
        $this->postJson('/api/backup/archives/2026-11-10-02-00-00.zip/link')->assertForbidden();
    }

    public function test_an_administrator_lists_the_archives_newest_first_with_the_schedule(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->getJson('/api/backup/archives')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', '2026-11-10-02-00-00.zip')
            ->assertJsonPath('data.0.size', 13)
            ->assertJsonPath('data.1.name', '2026-11-09-02-00-00.zip')
            ->assertJsonPath('meta.disk', self::DISK)
            ->assertJsonPath('meta.running', false)
            ->assertJsonPath('meta.schedule.run_at', '04:15')
            ->assertJsonPath('meta.retention.keep_all_days', (int) config('backup.cleanup.default_strategy.keep_all_backups_for_days'))
            ->assertJsonPath('meta.restore.doc', 'docs/RESTAURATION.md');
    }

    public function test_a_signed_link_downloads_the_archive_without_a_session(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $url = $this->postJson('/api/backup/archives/2026-11-10-02-00-00.zip/link')
            ->assertOk()
            ->assertJsonPath('data.name', '2026-11-10-02-00-00.zip')
            ->json('data.url');

        $this->app['auth']->forgetGuards();

        $response = $this->get($url)->assertOk()->assertDownload('2026-11-10-02-00-00.zip');
        $this->assertSame('newer archive', $response->streamedContent());
    }

    public function test_a_link_works_once(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));
        $url = (string) $this->postJson('/api/backup/archives/2026-11-10-02-00-00.zip/link')->json('data.url');
        $this->app['auth']->forgetGuards();

        $this->assertStringContainsString('grant=', $url);
        $this->get($url)->assertOk();
        $this->get($url)->assertNotFound();
    }

    public function test_a_link_is_bound_to_the_administrator_who_asked_for_it(): void
    {
        $admin = $this->makeUser('admin');
        Sanctum::actingAs($admin);
        $demoted = (string) $this->postJson('/api/backup/archives/2026-11-10-02-00-00.zip/link')->json('data.url');
        $blocked = (string) $this->postJson('/api/backup/archives/2026-11-09-02-00-00.zip/link')->json('data.url');
        $this->app['auth']->forgetGuards();

        $admin->forceFill(['is_blocked' => true])->save();
        $this->get($blocked)->assertForbidden();

        $admin->forceFill(['is_blocked' => false])->save();
        $admin->syncRoles(['user']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->get($demoted)->assertForbidden();
    }

    public function test_a_grant_of_one_archive_does_not_open_another(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));
        $url = (string) $this->postJson('/api/backup/archives/2026-11-10-02-00-00.zip/link')->json('data.url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->app['auth']->forgetGuards();

        $forged = URL::temporarySignedRoute(
            'backup.archives.download',
            now()->addMinute(),
            ['name' => '2026-11-09-02-00-00.zip', 'grant' => $query['grant']],
        );

        $this->get($forged)->assertNotFound();
    }

    public function test_a_link_that_is_unsigned_tampered_or_expired_is_refused(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));
        $url = (string) $this->postJson('/api/backup/archives/2026-11-10-02-00-00.zip/link')->json('data.url');
        $this->app['auth']->forgetGuards();

        $this->get('/api/backup/archives/2026-11-10-02-00-00.zip/download')->assertForbidden();
        $this->get(str_replace('2026-11-10', '2026-11-09', $url))->assertForbidden();

        $this->travel(6)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_a_name_outside_the_listing_is_never_served(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        foreach (['secret.zip', 'notes.txt', 'missing.zip', '..%2Fsecret.zip', '..%5Csecret.zip', '.env', '%2E%2E%2F%2E%2E%2F.env'] as $name) {
            $status = $this->postJson("/api/backup/archives/{$name}/link")->getStatusCode();
            $this->assertContains($status, [404, 405], "[{$name}] must not get a link");
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_blocked' => false, 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }
}
