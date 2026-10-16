<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\sendEmailNotification;
use App\Services\ForgotPasswordUserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Every NEW password is at least 12 characters long (Password::defaults(),
 * Supabase GOTRUE_PASSWORD_MIN_LENGTH), on sign-up, reset and change, and the
 * password generated for an account created by an administrator follows it.
 * The users resource (/api/users, /rest/v1/users) applies the same rule when
 * an administrator supplies the password and refuses a password on update.
 * An existing shorter password still logs in and can still be changed.
 */
class PasswordMinimumLengthTest extends TestCase
{
    use RefreshDatabase;

    private const ELEVEN = 'Abcdefg-12!';

    private const TWELVE = 'Abcdefgh-12!';

    private const LEGACY_EIGHT = 'Passer1!';

    protected function setUp(): void
    {
        parent::setUp();

        config(['supabase-auth.hibp.enabled' => false]);
        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertSame(11, strlen(self::ELEVEN));
        $this->assertSame(12, strlen(self::TWELVE));
    }

    private function makeUser(string $password = self::LEGACY_EIGHT): User
    {
        return User::factory()->create([
            'password' => Hash::make($password),
            'email_verified_at' => now(),
            'is_blocked' => false,
            'otp_enabled' => false,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function registration(string $password): array
    {
        return [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.test',
            'password' => $password,
            'password_confirmation' => $password,
        ];
    }

    public function test_sign_up_refuses_a_password_shorter_than_twelve_characters(): void
    {
        Notification::fake();

        $this->postJson('/api/register', $this->registration(self::ELEVEN))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
        $this->assertDatabaseMissing('users', ['email' => 'ada@example.test']);

        $this->postJson('/api/register', $this->registration(self::TWELVE))->assertCreated();
    }

    public function test_a_reset_refuses_a_password_shorter_than_twelve_characters(): void
    {
        $user = $this->makeUser();
        $token = app(ForgotPasswordUserService::class)->createToken($user->email);

        $reset = fn (string $password) => $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'expires' => now()->addHour()->timestamp,
            'password' => $password,
            'password_confirmation' => $password,
        ]);

        $reset(self::ELEVEN)->assertStatus(422)->assertJsonValidationErrors(['password']);
        $this->assertTrue(Hash::check(self::LEGACY_EIGHT, $user->fresh()->password));

        $reset(self::TWELVE)->assertOk();
        $this->assertTrue(Hash::check(self::TWELVE, $user->fresh()->password));
    }

    public function test_a_change_refuses_a_short_new_password_but_accepts_a_short_current_one(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $change = fn (string $password) => $this->postJson('/api/reset-password', [
            'current_password' => self::LEGACY_EIGHT,
            'password' => $password,
            'password_confirmation' => $password,
        ]);

        $change(self::ELEVEN)->assertStatus(422)->assertJsonValidationErrors(['password']);
        $this->assertTrue(Hash::check(self::LEGACY_EIGHT, $user->fresh()->password));

        $change(self::TWELVE)->assertOk();
        $this->assertTrue(Hash::check(self::TWELVE, $user->fresh()->password));
    }

    public function test_an_account_with_a_legacy_short_password_still_logs_in(): void
    {
        $user = $this->makeUser();
        $user->assignRole('user');

        $this->postJson('/api/login', ['email' => $user->email, 'password' => self::LEGACY_EIGHT])
            ->assertOk();
    }

    public function test_an_administrator_cannot_create_an_account_with_a_short_password(): void
    {
        $admin = $this->makeUser();
        $admin->assignRole('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Notification::fake();
        Sanctum::actingAs($admin);

        $account = fn (string $email, string $password): array => [
            'first_name' => 'New',
            'last_name' => 'Member',
            'email' => $email,
            'password' => $password,
        ];

        // Orion fills the model from the raw request (orion.use_validated=false):
        // the Form Request is the only barrier.
        $this->postJson('/api/users', $account('short@example.test', self::ELEVEN))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
        $this->assertDatabaseMissing('users', ['email' => 'short@example.test']);

        $this->postJson('/api/users', $account('long@example.test', self::TWELVE))->assertSuccessful();
        $this->assertTrue(Hash::check(self::TWELVE, User::where('email', 'long@example.test')->firstOrFail()->password));

        // Same Form Request behind /rest/v1/users.
        $response = $this->postJson('/rest/v1/users', $account('rest@example.test', self::ELEVEN))
            ->assertStatus(422)
            ->assertJsonPath('code', 'PT422');
        $this->assertArrayHasKey('password', json_decode((string) $response->json('details'), true, 512, JSON_THROW_ON_ERROR));
        $this->assertDatabaseMissing('users', ['email' => 'rest@example.test']);
    }

    public function test_a_profile_update_never_changes_the_password(): void
    {
        $user = $this->makeUser();
        $user->assignRole('user');
        $hash = $user->password;
        Sanctum::actingAs($user);

        $profile = ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => $user->email];

        // The password only changes through /api/reset-password (current password or token).
        $this->patchJson("/api/users/{$user->slug}", $profile + ['password' => self::TWELVE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertTrue(Hash::check(self::LEGACY_EIGHT, $user->fresh()->password));

        $response = $this->patchJson("/rest/v1/users?id=eq.{$user->id}", $profile + ['password' => self::TWELVE])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PT422');
        $this->assertArrayHasKey('password', json_decode((string) $response->json('details'), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame($hash, $user->fresh()->password);

        // Nor do the identifiers and the confirmation flag, on either path.
        foreach (['slug' => 'taken-over', 'uuid' => 'not-a-uuid', 'confirmed' => true] as $column => $value) {
            $this->patchJson("/api/users/{$user->slug}", $profile + [$column => $value])
                ->assertStatus(422)
                ->assertJsonValidationErrors([$column]);

            $response = $this->patchJson("/rest/v1/users?id=eq.{$user->id}", $profile + [$column => $value])
                ->assertStatus(422)
                ->assertJsonPath('code', 'PT422');
            $this->assertArrayHasKey($column, json_decode((string) $response->json('details'), true, 512, JSON_THROW_ON_ERROR));
        }
        $this->assertSame($user->slug, $user->fresh()->slug);

        // Without a password the profile update goes through.
        $this->patchJson("/api/users/{$user->slug}", $profile)->assertOk();
        $this->assertSame('Ada', $user->fresh()->first_name);
        $this->assertSame($hash, $user->fresh()->password);
    }

    public function test_a_generated_password_is_at_least_twelve_characters(): void
    {
        $admin = $this->makeUser();
        $admin->assignRole('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Notification::fake();
        Sanctum::actingAs($admin);

        // No password, or an empty one, both mean "generate one".
        foreach (['new.member@example.test' => [], 'empty.member@example.test' => ['password' => null]] as $email => $password) {
            $this->postJson('/api/users', [
                'first_name' => 'New',
                'last_name' => 'Member',
                'email' => $email,
            ] + $password)->assertSuccessful();

            $created = User::where('email', $email)->firstOrFail();
            Notification::assertSentTo($created, sendEmailNotification::class, function (sendEmailNotification $notification): bool {
                $this->assertGreaterThanOrEqual(12, strlen((string) $notification->code));

                return true;
            });
        }
    }
}
