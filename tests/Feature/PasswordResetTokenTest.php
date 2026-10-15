<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ForgotPasswordUserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Password reset tokens: stored hashed, rotated on every request, single use,
 * and valid for `app.time_expiration_token` MINUTES.
 */
class PasswordResetTokenTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> */
    protected array $headers = ['Accept-Language' => 'fr'];

    private function makeUser(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'is_blocked' => false,
        ]);
    }

    private function reset(User $user, string $token, string $password = 'N3w-Passw0rd!')
    {
        return $this->postJson('/api/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'expires' => now()->addHour()->timestamp,
            'password' => $password,
            'password_confirmation' => $password,
        ], $this->headers);
    }

    public function test_forgot_password_stores_only_a_hash_of_the_token(): void
    {
        Notification::fake();
        $user = $this->makeUser();

        $this->postJson('/api/forgot-password', ['email' => $user->email], $this->headers)->assertOk();

        $stored = DB::table('password_reset_tokens')->where('email', $user->email)->value('token');
        $this->assertNotNull($stored);
        $this->assertTrue(Hash::isHashed($stored));
    }

    public function test_each_request_rotates_the_token(): void
    {
        $user = $this->makeUser();
        $service = app(ForgotPasswordUserService::class);

        $first = $service->createToken($user->email);
        $second = $service->createToken($user->email);

        $this->assertNotSame($first, $second);
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', $user->email)->count());
        $this->reset($user, $first)->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_a_valid_token_resets_the_password_once(): void
    {
        $user = $this->makeUser();
        $token = app(ForgotPasswordUserService::class)->createToken($user->email);

        $this->reset($user, $token)->assertOk()->assertJsonPath('success', true);
        $this->assertTrue(Hash::check('N3w-Passw0rd!', $user->fresh()->password));

        $this->reset($user, $token, 'Other-Passw0rd!')->assertStatus(422);
    }

    public function test_the_token_expires_after_the_configured_minutes(): void
    {
        config(['app.time_expiration_token' => 180]);
        $user = $this->makeUser();
        $token = app(ForgotPasswordUserService::class)->createToken($user->email);

        DB::table('password_reset_tokens')->where('email', $user->email)
            ->update(['created_at' => now()->subMinutes(181)]);

        $this->reset($user, $token)->assertStatus(422)->assertJsonPath('success', false);
        $this->assertFalse(Hash::check('N3w-Passw0rd!', $user->fresh()->password));
    }

    public function test_a_legacy_clear_text_token_row_is_rejected_without_crashing(): void
    {
        $user = $this->makeUser();
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => 'legacy-clear-text-token',
            'created_at' => now(),
        ]);

        $this->reset($user, 'legacy-clear-text-token')->assertStatus(422);
    }
}
