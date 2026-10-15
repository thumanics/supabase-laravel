<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\sendEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * An account created by an administrator without a password receives a
 * generated one by e-mail; a mail failure never turns the creation into a 500.
 */
class AccountMailFailureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function admin(): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $user->assignRole('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    public function test_a_created_user_receives_the_generated_password(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/users', [
            'first_name' => 'New',
            'last_name' => 'Member',
            'email' => 'new.member@example.test',
        ])->assertSuccessful();

        $created = User::where('email', 'new.member@example.test')->firstOrFail();
        $this->assertTrue($created->hasRole('user'));

        Notification::assertSentTo($created, sendEmailNotification::class, function (sendEmailNotification $notification) use ($created) {
            $this->assertSame('account_created', $notification->type);
            $this->assertTrue(Hash::check($notification->code, $created->password), 'the mailed password must be the stored one');

            $html = $notification->toMail($created)->render();
            $this->assertStringContainsString(e($notification->code), (string) $html, 'the password must be printed verbatim');

            return true;
        });
    }

    public function test_user_creation_succeeds_even_when_the_mail_fails(): void
    {
        // Every mail notification throws, as a failing transport would
        // (QUEUE_CONNECTION=sync in tests: queued notifications run inline).
        app(ChannelManager::class)->extend('mail', fn () => new class
        {
            public function send($notifiable, $notification): void
            {
                throw new RuntimeException('SMTP unavailable');
            }
        });
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/users', [
            'first_name' => 'New',
            'last_name' => 'Member',
            'email' => 'unlucky.member@example.test',
        ])
            ->assertStatus(201)
            ->assertJsonPath('mail_sent', false);

        $this->assertTrue(User::where('email', 'unlucky.member@example.test')->exists());
    }
}
