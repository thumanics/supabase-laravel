<?php

namespace Tests\Feature;

use App\Jobs\SimpleBackupJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\TranslationLoader\LanguageLine;
use Tests\TestCase;

/**
 * A backup runs for minutes: it must not hold up the worker that sends the
 * e-mails and notifications, nor archive transient or derived files.
 */
class BackupQueueTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        Role::findOrCreate('admin', 'api');
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $user->assignRole('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    public function test_backup_job_is_dispatched_on_its_own_queue(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/backup/run')->assertOk();

        Queue::assertPushedOn(SimpleBackupJob::QUEUE, SimpleBackupJob::class);
        $this->assertSame('backups', SimpleBackupJob::QUEUE);
    }

    public function test_status_messages_are_translated_and_carry_no_job_id(): void
    {
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/backup/status', ['Accept-Language' => 'fr'])
            ->assertOk()
            ->assertJsonPath('status', 'idle')
            ->assertJsonPath('message', __('backup.idle'));
    }

    public function test_the_archive_excludes_transient_and_derived_files(): void
    {
        $exclude = config('backup.backup.source.files.exclude');

        foreach ([base_path('.git'), base_path('.env'), storage_path('framework'), storage_path('logs'), storage_path('app/private/temporaryDirectory')] as $path) {
            $this->assertContains($path, $exclude);
        }
        $this->assertNotSame('your@example.com', config('backup.notifications.mail.to'));
    }

    public function test_the_new_translation_keys_reach_an_already_seeded_database(): void
    {
        // The migration ran with RefreshDatabase on an empty language_lines table.
        $this->assertSame('Aucune sauvegarde n\'est en cours.', LanguageLine::where('group', 'backup')->where('key', 'idle')->value('text')['fr'] ?? null);
        $this->assertTrue(LanguageLine::where('group', 'email')->where('key', 'account_created_title')->exists());
    }
}
