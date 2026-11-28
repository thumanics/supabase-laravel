<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Studio\LogDrains\HostResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use SupabaseLaravel\Auth\Contracts\SmsSender;
use SupabaseLaravel\Auth\Services\Jwt;
use SupabaseLaravel\Auth\Services\Sms\AndroidGatewaySmsSender;
use SupabaseLaravel\Auth\Services\Sms\TwilioSmsSender;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * Sign-in by text message: a code is sent to a number the account proved
 * it holds, works once, and nothing tells whether a number is known.
 */
class PhoneOtpTest extends AuthTestCase
{
    /** @var list<array{0: string, 1: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['supabase-auth.sms.enabled' => true]);

        $this->app->instance(SmsSender::class, new class($this->sent) implements SmsSender
        {
            /** @param list<array{0: string, 1: string}> $sent */
            public function __construct(private array &$sent) {}

            public function send(string $phone, string $message): void
            {
                $this->sent[] = [$phone, $message];
            }
        });
    }

    public function test_a_verified_number_signs_in_with_the_code_once(): void
    {
        $user = $this->account('+33612345678', verified: true);

        $this->postJson('/auth/v1/otp', ['phone' => '06 12 34 56 78'])->assertOk();
        $this->assertSame([], $this->sent, 'a national number is not dialled');

        $this->postJson('/auth/v1/otp', ['phone' => '+33 6 12 34 56 78'])->assertOk();
        $this->assertSame('+33612345678', $this->sent[0][0]);
        $code = $this->lastCode();

        $this->postJson('/auth/v1/otp/verify', ['phone' => '+33612345678', 'token' => '000000'])->assertUnauthorized();

        $this->postJson('/auth/v1/otp/verify', ['phone' => '+33612345678', 'token' => $code])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonStructure(['access_token', 'refresh_token']);

        $this->postJson('/auth/v1/otp/verify', ['phone' => '+33612345678', 'token' => $code])->assertUnauthorized();
        $this->assertDatabaseHas('auth_audit_log', ['event' => 'sms_otp_used', 'user_id' => $user->id]);
    }

    public function test_an_unknown_an_unverified_or_a_blocked_number_gets_the_same_answer_and_no_code(): void
    {
        $this->account('+33611111111', verified: false);
        $blocked = $this->account('+33622222222', verified: true);
        $blocked->forceFill(['is_blocked' => true])->saveQuietly();

        foreach (['+33611111111', '+33622222222', '+33699999999', 'not a number'] as $phone) {
            $this->postJson('/auth/v1/otp', ['phone' => $phone])
                ->assertOk()
                ->assertExactJson(['message' => 'If the number is known, a code has been sent.']);
        }

        $this->assertSame([], $this->sent);
    }

    public function test_a_number_shared_by_two_accounts_opens_none(): void
    {
        $this->account('+33633333333', verified: true);
        $this->account('+33633333333', verified: true);

        $this->postJson('/auth/v1/otp', ['phone' => '+33633333333'])->assertOk();

        $this->assertSame([], $this->sent);
    }

    public function test_a_code_is_dropped_after_too_many_wrong_attempts(): void
    {
        $this->account('+33644444444', verified: true);
        config(['supabase-auth.sms.max_attempts' => 2]);

        $this->postJson('/auth/v1/otp', ['phone' => '+33644444444'])->assertOk();
        $code = $this->lastCode();

        $this->postJson('/auth/v1/otp/verify', ['phone' => '+33644444444', 'token' => '111111'])->assertUnauthorized();
        $this->postJson('/auth/v1/otp/verify', ['phone' => '+33644444444', 'token' => '222222'])->assertUnauthorized();
        $this->postJson('/auth/v1/otp/verify', ['phone' => '+33644444444', 'token' => $code])->assertUnauthorized();
    }

    public function test_a_signed_in_account_verifies_its_number_and_a_new_number_is_unverified_again(): void
    {
        $user = $this->account('+33655555555', verified: false);
        // A real session, just opened: /phone/verify needs a recent authentication (auth.reauth).
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);

        $this->send($device, 'POST', '/auth/v1/phone/challenge')->assertOk();
        $this->send($device, 'POST', '/auth/v1/phone/verify', ['token' => '000000'])->assertUnauthorized();
        $this->assertNull($user->fresh()->phone_verified_at);

        $this->send($device, 'POST', '/auth/v1/phone/challenge')->assertOk();
        $this->send($device, 'POST', '/auth/v1/phone/verify', ['token' => $this->lastCode()])->assertOk()->assertJsonPath('phone_verified', true);
        $this->assertNotNull($user->fresh()->phone_verified_at);

        $user->fresh()->update(['phone' => '+33666666666']);
        $this->assertNull($user->fresh()->phone_verified_at);
    }

    public function test_an_anonymous_user_that_verifies_a_number_becomes_a_permanent_one(): void
    {
        app(AuthSettings::class)->update([AuthSettings::ANONYMOUS_SIGN_INS => true]);
        $session = $this->postJson('/auth/v1/signup', ['data' => []])->assertOk()->assertJsonPath('user.is_anonymous', true);
        $device = $this->tokenDevice((string) $session->json('access_token'));
        $user = User::query()->sole();

        // Long after the sign-in: an anonymous user has nothing to reauthenticate with.
        $this->travel(2)->hours();
        $session = $this->postJson('/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $session->json('refresh_token')])->assertOk();
        $device = $this->tokenDevice((string) $session->json('access_token'));

        $this->send($device, 'PUT', '/auth/v1/user', ['phone' => '+33677777777'])->assertOk()->assertJsonPath('is_anonymous', true);
        $this->send($device, 'POST', '/auth/v1/phone/challenge')->assertOk();
        $this->assertTrue((bool) $user->refresh()->is_anonymous);

        $this->send($device, 'POST', '/auth/v1/phone/verify', ['token' => $this->lastCode()])->assertOk()->assertJsonPath('phone_verified', true);

        $user->refresh();
        $this->assertFalse((bool) $user->is_anonymous);
        $this->assertNotNull($user->phone_verified_at);

        $refreshed = $this->postJson('/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $session->json('refresh_token')])
            ->assertOk()
            ->assertJsonPath('user.is_anonymous', false);
        $this->assertFalse(app(Jwt::class)->decode((string) $refreshed->json('access_token'))['is_anonymous']);
    }

    public function test_everything_answers_not_found_while_the_feature_is_off(): void
    {
        config(['supabase-auth.sms.enabled' => false]);
        $this->account('+33677777777', verified: true);

        $this->postJson('/auth/v1/otp', ['phone' => '+33677777777'])->assertNotFound();
        $this->postJson('/auth/v1/otp/verify', ['phone' => '+33677777777', 'token' => '123456'])->assertNotFound();
        $this->assertSame([], $this->sent);
    }

    public function test_the_android_gateway_driver_posts_the_message_to_the_phone(): void
    {
        // The installation allows private networks here (STUDIO_LOG_DRAINS_ALLOW_PRIVATE, off by default).
        config(['studio.log_drains.allow_private_networks' => true]);
        // No real DNS in tests: every name resolves to a public address.
        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::fake(['192.168.1.50:8080/*' => Http::response(['id' => 'm1', 'state' => 'Pending'], 202)]);
        config(['supabase-auth.sms.android_gateway' => ['url' => 'http://192.168.1.50:8080/', 'username' => 'sms', 'password' => 'pw', 'sim_number' => null]]);

        app(AndroidGatewaySmsSender::class)->send('+221700000000', 'Your code is 123456');

        Http::assertSent(fn ($request): bool => $request->url() === 'http://192.168.1.50:8080/message'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('sms:pw'))
            && $request['textMessage'] === ['text' => 'Your code is 123456']
            && $request['phoneNumbers'] === ['+221700000000']
            && ! isset($request['simNumber']));

        // A private server: another path, the same body.
        Http::fake(['sms.example.com/*' => Http::response(['id' => 'm2'], 202)]);
        config(['supabase-auth.sms.android_gateway.url' => 'https://sms.example.com', 'supabase-auth.sms.android_gateway.path' => '/api/3rdparty/v1/messages']);
        app(AndroidGatewaySmsSender::class)->send('+221700000000', 'Your code is 123456');
        Http::assertSent(fn ($request): bool => $request->url() === 'https://sms.example.com/api/3rdparty/v1/messages');

        config(['supabase-auth.sms.android_gateway.url' => null]);
        $this->expectException(\RuntimeException::class);
        app(AndroidGatewaySmsSender::class)->send('+221700000000', 'x');
    }

    public function test_the_android_gateway_is_checked_when_the_message_leaves(): void
    {
        Http::fake();
        config(['supabase-auth.sms.android_gateway' => ['url' => 'http://169.254.169.254', 'username' => 'sms', 'password' => 'pw', 'sim_number' => null]]);

        try {
            app(AndroidGatewaySmsSender::class)->send('+221700000000', 'Your code is 123456');
            $this->fail('A metadata address must be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refused', $e->getMessage());
        }

        // Nothing left, so the credentials went nowhere.
        Http::assertNothingSent();
    }

    public function test_the_twilio_driver_posts_the_message_with_the_account_credentials(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201)]);
        config(['supabase-auth.sms.twilio' => ['account_sid' => 'AC123', 'auth_token' => 'token', 'from' => '+15005550006', 'messaging_service_sid' => null]]);

        app(TwilioSmsSender::class)->send('+33612345678', 'Your code is 123456');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.twilio.com/2010-04-01/Accounts/AC123/Messages.json'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('AC123:token'))
            && $request['To'] === '+33612345678'
            && $request['From'] === '+15005550006'
            && $request['Body'] === 'Your code is 123456');
    }

    private function account(string $phone, bool $verified): User
    {
        $user = $this->makeUser();
        $user->forceFill(['phone' => $phone, 'phone_verified_at' => $verified ? now() : null])->saveQuietly();

        return $user;
    }

    private function lastCode(): string
    {
        preg_match('/\b(\d{6})\b/', $this->sent[array_key_last($this->sent)][1], $matches);

        return $matches[1];
    }
}
