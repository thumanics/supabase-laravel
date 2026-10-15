<?php

namespace Tests\Feature;

use App\Models\User;
use BenBjurstrom\Otpz\Enums\OtpStatus;
use BenBjurstrom\Otpz\Models\Otp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The OTP second factor is bound to the authenticated account: a code (or an
 * otp_id) belonging to someone else can neither be verified nor reset, and only
 * an ACTIVE, unexpired code with attempts left is accepted. otps.id is a UUID.
 */
class OtpBindingTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> */
    protected array $headers = ['Accept-Language' => 'fr'];

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('user', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeUser(): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_blocked' => false,
            'otp_enabled' => true,
        ]);
        $user->assignRole('user');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function makeOtp(User $user, string $code = '12345', array $attributes = []): Otp
    {
        return $user->otps()->create(array_merge([
            'code' => $code,
            'status' => OtpStatus::ACTIVE,
            'ip_address' => '127.0.0.1',
            'remember' => false,
        ], $attributes));
    }

    public function test_a_user_cannot_verify_another_users_otp(): void
    {
        $victim = $this->makeUser();
        $otp = $this->makeOtp($victim);

        Sanctum::actingAs($this->makeUser());

        $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '12345'], $this->headers)
            ->assertStatus(404);

        $this->assertSame(OtpStatus::ACTIVE, $otp->fresh()->status);
        $this->assertSame(0, (int) $otp->fresh()->attempts);
    }

    public function test_the_owner_can_verify_their_active_code_once(): void
    {
        $user = $this->makeUser();
        $otp = $this->makeOtp($user);

        Sanctum::actingAs($user);

        $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '12345'], $this->headers)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(OtpStatus::USED, $otp->fresh()->status);
        $this->assertTrue($user->getUserOtpStatus());

        // Single use.
        $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '12345'], $this->headers)
            ->assertStatus(404);
    }

    public function test_a_superseded_code_is_rejected(): void
    {
        $user = $this->makeUser();
        $otp = $this->makeOtp($user, '12345', ['status' => OtpStatus::SUPERSEDED]);

        Sanctum::actingAs($user);

        $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '12345'], $this->headers)
            ->assertStatus(404);
    }

    public function test_an_expired_code_is_rejected(): void
    {
        $user = $this->makeUser();
        $otp = $this->makeOtp($user);
        $otp->forceFill(['created_at' => now()->subMinutes((int) config('otpz.expiration', 5) + 1)])->save();

        Sanctum::actingAs($user);

        $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '12345'], $this->headers)
            ->assertStatus(404);

        $this->assertSame(OtpStatus::EXPIRED, $otp->fresh()->status);
    }

    public function test_attempts_are_capped_and_remaining_count_is_exact(): void
    {
        $user = $this->makeUser();
        $otp = $this->makeOtp($user);

        Sanctum::actingAs($user);

        $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '00000'], $this->headers)
            ->assertStatus(401)->assertJsonPath('remaining_attempts', 2);
        $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '00000'], $this->headers)
            ->assertStatus(401)->assertJsonPath('remaining_attempts', 1);
        $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '00000'], $this->headers)
            ->assertStatus(401)->assertJsonPath('remaining_attempts', 0);

        // Even the right code is refused once the quota is reached.
        $this->postJson('/api/verify-otp', ['otp_id' => $otp->id, 'code' => '12345'], $this->headers)
            ->assertStatus(404);
        $this->assertSame(OtpStatus::ATTEMPTED, $otp->fresh()->status);
    }

    public function test_resend_goes_to_the_caller_and_never_resets_a_foreign_otp(): void
    {
        Mail::fake();
        Notification::fake();

        $victim = $this->makeUser();
        $victimOtp = $this->makeOtp($victim);
        $victimOtp->forceFill(['attempts' => 3])->save();

        $caller = $this->makeUser();
        Sanctum::actingAs($caller);

        $response = $this->postJson('/api/send-otp', ['otp_id' => $victimOtp->id], $this->headers)
            ->assertOk();

        $this->assertSame(3, (int) $victimOtp->fresh()->attempts, 'a foreign attempt counter must not be reset');
        $this->assertSame($caller->id, (int) Otp::findOrFail($response->json('otp_id'))->user_id);
    }

    public function test_codes_are_stored_hashed(): void
    {
        $user = $this->makeUser();
        $otp = $this->makeOtp($user, '54321');

        $this->assertTrue(Hash::check('54321', $otp->fresh()->code));
    }
}
