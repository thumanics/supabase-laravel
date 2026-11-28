<?php

namespace Tests\Feature;

use App\Http\Controllers\Actions\CreateOtp;
use App\Http\Controllers\Auth\OtpController;
use App\Models\User;
use BenBjurstrom\Otpz\Enums\OtpStatus;
use BenBjurstrom\Otpz\Models\Otp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The e-mailed code allowed three guesses per code, but nothing counted the
 * guesses ACROSS codes: whoever held the password could ask for a new code
 * and guess again, for ever. The wrong guesses of an account are now counted
 * whatever the code, and too many of them close the second factor for a while.
 */
class OtpLockoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ThrottleRequests::class);
        Role::findOrCreate('user', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_wrong_guesses_are_counted_across_codes_and_lock_the_account(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $wrong = 0;
        $last = null;

        // Three guesses per code: a fresh code every time the previous one is burnt.
        while ($wrong < OtpController::MAX_FAILURES) {
            $otp = $this->makeOtp($user);

            for ($guess = 0; $guess < 3 && $wrong < OtpController::MAX_FAILURES; $guess++) {
                $last = $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '000000']);
                $wrong++;

                if ($wrong < OtpController::MAX_FAILURES) {
                    $last->assertStatus(401);
                }
            }
        }

        $last->assertStatus(429)->assertJsonPath('attempts_exceeded', true);

        // Locked: the right code of a brand new one is refused as well.
        $fresh = $this->makeOtp($user, '654321');
        $this->postJson('/api/verify-otp', ['otp_id' => $fresh->id, 'code' => '654321'])
            ->assertStatus(429)
            ->assertJsonPath('attempts_exceeded', true);
        $this->assertSame(OtpStatus::ACTIVE, $fresh->fresh()->status, 'a locked account does not consume a code');

        // And no new code is sent.
        Notification::fake();
        $this->postJson('/api/send-otp')->assertStatus(429);
        Notification::assertNothingSent();

        // After the lock: a code works again and the count starts over.
        $this->travel(OtpController::LOCK_SECONDS + 1)->seconds();
        $after = $this->makeOtp($user, '654321');
        $this->postJson('/api/verify-otp', ['otp_id' => $after->id, 'code' => '654321'])->assertOk();
    }

    public function test_the_lock_burns_the_pending_codes(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        RateLimiter::increment(OtpController::failuresKey($user), 3600, OtpController::MAX_FAILURES - 1);

        $otp = $this->makeOtp($user, '654321');
        $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '000000'])->assertStatus(429);

        $this->assertNotSame(OtpStatus::ACTIVE, $otp->fresh()->status);
    }

    public function test_the_lock_ends_the_pending_token(): void
    {
        $user = $this->makeUser();
        $token = $user->createToken('device');
        RateLimiter::increment(OtpController::failuresKey($user), 3600, OtpController::MAX_FAILURES - 1);
        $otp = $this->makeOtp($user, '654321');

        $this->withToken($token->plainTextToken)
            ->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '000000'])
            ->assertStatus(429);

        $this->assertNull($token->accessToken->fresh(), 'the credential that was guessing is revoked');
    }

    public function test_a_right_code_forgets_the_wrong_guesses_and_an_account_is_not_locked_by_another(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        RateLimiter::increment(OtpController::failuresKey($other), 3600, OtpController::MAX_FAILURES);
        RateLimiter::hit(OtpController::lockKey($other), OtpController::LOCK_SECONDS);

        Sanctum::actingAs($user);
        $otp = $this->makeOtp($user, '654321');
        $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '000000'])->assertStatus(401);
        $this->assertSame(1, (int) RateLimiter::attempts(OtpController::failuresKey($user)));

        $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '654321'])->assertOk();
        $this->assertSame(0, (int) RateLimiter::attempts(OtpController::failuresKey($user)));
    }

    public function test_a_code_has_six_digits(): void
    {
        Notification::fake();
        $user = $this->makeUser();

        [, $code] = (new CreateOtp)->handle($user);

        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
    }

    private function makeUser(): User
    {
        $user = User::factory()->create(['otp_enabled' => true]);
        $user->assignRole('user');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function makeOtp(User $user, string $code = '123456'): Otp
    {
        $user->otps()->where('status', OtpStatus::ACTIVE)->update(['status' => OtpStatus::SUPERSEDED]);

        return $user->otps()->create([
            'code' => $code,
            'status' => OtpStatus::ACTIVE,
            'ip_address' => '127.0.0.1',
            'remember' => false,
        ]);
    }
}
