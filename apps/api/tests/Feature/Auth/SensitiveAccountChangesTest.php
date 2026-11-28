<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use SupabaseLaravel\Auth\Contracts\SmsSender;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\OneTimeToken;
use SupabaseLaravel\Auth\Notifications\EmailChangedNotification;
use SupabaseLaravel\Auth\Notifications\EmailChangeNotification;
use SupabaseLaravel\Auth\Services\EmailChangeService;

/**
 * What a session that was left open (or stolen) must not turn into a new
 * way to sign in: a phone number, an address, a link.
 */
class SensitiveAccountChangesTest extends AuthTestCase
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

    // ------------------------------------------------------------------
    // Phone number
    // ------------------------------------------------------------------

    public function test_a_stale_session_cannot_set_a_phone_number(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['phone' => '+33612345678', 'phone_verified_at' => now()])->save();
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);

        $this->travel(6)->minutes();

        $this->send($device, 'PUT', '/auth/v1/user', ['phone' => '+33698765432', 'data' => ['plan' => 'pro']])
            ->assertStatus(403)
            ->assertJsonPath('reauthentication_required', true);
        $this->send($device, 'PUT', '/auth/v1/user', ['phone' => ''])
            ->assertStatus(403)
            ->assertJsonPath('reauthentication_required', true);

        $user->refresh();
        $this->assertSame('+33612345678', $user->phone);
        $this->assertNotNull($user->phone_verified_at);
        $this->assertNull($user->raw_user_meta_data, 'a refused request writes nothing');

        // The number the account already has, written another way: nothing changes, nothing is asked.
        $this->send($device, 'PUT', '/auth/v1/user', ['phone' => '+33 6 12 34 56 78'])->assertOk();

        $this->send($device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->send($device, 'PUT', '/auth/v1/user', ['phone' => '+33698765432'])->assertOk()->assertJsonPath('phone', '+33698765432');
        $this->assertNull($user->fresh()->phone_verified_at);
    }

    public function test_a_personal_access_token_never_sets_a_phone_number(): void
    {
        $user = $this->makeUser();
        $device = $this->tokenDevice($user->createToken('script')->plainTextToken);

        $this->send($device, 'PUT', '/auth/v1/user', ['phone' => '+33698765432'])->assertStatus(403);

        $this->assertNull($user->fresh()->phone);
    }

    public function test_a_stale_session_cannot_verify_a_phone_number(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['phone' => '+33655555555', 'phone_verified_at' => null])->saveQuietly();
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);

        $this->travel(6)->minutes();

        $this->send($device, 'POST', '/auth/v1/phone/challenge')->assertOk();
        $code = $this->lastCode();

        $this->send($device, 'POST', '/auth/v1/phone/verify', ['token' => $code])
            ->assertStatus(403)
            ->assertJsonPath('reauthentication_required', true)
            ->assertJsonPath('error_code', 'reauthentication_needed');
        $this->assertNull($user->fresh()->phone_verified_at);

        // The number is not verified: it opens no session.
        $this->json('POST', '/auth/v1/otp', ['phone' => '+33655555555'])->assertOk();
        $this->app->terminate();
        $this->assertCount(1, $this->sent, 'no sign-in code for an unverified number');

        // The refusal did not spend the code: once the password is given, the same request passes.
        $this->send($device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->send($device, 'POST', '/auth/v1/phone/verify', ['token' => $code])->assertOk()->assertJsonPath('phone_verified', true);
        $this->assertNotNull($user->fresh()->phone_verified_at);
    }

    // ------------------------------------------------------------------
    // E-mail address
    // ------------------------------------------------------------------

    public function test_the_link_of_a_new_address_changes_it_and_opens_no_session(): void
    {
        $user = $this->makeUser();
        $oldEmail = $user->email;
        $first = $this->tokenDevice($this->tokenLogin($user, 'laptop')['token']);
        $second = $this->tokenDevice($this->tokenLogin($user, 'phone')['token']);
        $browser = $this->browserLogin($user);

        $token = $this->requestChange($first, 'new@example.test');
        $sessions = AuthSession::query()->where('user_id', $user->id)->count();

        // Whoever holds the link, signed in or not: the address changes, nothing else.
        $anonymous = ['jar' => []];
        $answer = $this->send($anonymous, 'POST', '/auth/v1/verify', ['type' => 'email_change', 'token_hash' => $token])
            ->assertOk()
            ->assertJsonPath('user.email', 'new@example.test')
            ->assertJsonMissingPath('access_token')
            ->assertJsonMissingPath('refresh_token')
            ->assertJsonMissingPath('aal')
            ->json();
        $this->assertArrayNotHasKey('session', $answer);

        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->assertSame($sessions, AuthSession::query()->where('user_id', $user->id)->count(), 'no session was opened');
        $this->send($anonymous, 'GET', '/auth/v1/user')->assertStatus(401);

        // Every session of the account ends: the former address may have been the thief's.
        $this->send($first, 'GET', '/auth/v1/user')->assertStatus(401);
        $this->send($second, 'GET', '/auth/v1/user')->assertStatus(401);
        $this->send($browser, 'GET', '/auth/v1/user')->assertStatus(401);
        $this->assertSame(0, AuthSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->count());

        // The former address is told.
        Notification::assertSentOnDemand(EmailChangedNotification::class, function (EmailChangedNotification $mail, array $channels, AnonymousNotifiable $notifiable) use ($oldEmail): bool {
            return $notifiable->routes['mail'] === $oldEmail && $mail->newEmail === 'new@example.test';
        });
    }

    public function test_the_link_of_a_new_address_opens_no_session_for_a_token_client(): void
    {
        $user = $this->makeUser();
        $token = $this->requestChange($this->tokenDevice($this->tokenLogin($user)['token']), 'new@example.test');
        $sessions = AuthSession::query()->where('user_id', $user->id)->count();

        $this->json('POST', '/auth/v1/verify', ['type' => 'email_change', 'email' => 'new@example.test', 'token' => $token], ['apikey' => 'anon.key.of-the-project'])
            ->assertOk()
            ->assertJsonPath('user.email', 'new@example.test')
            ->assertJsonMissingPath('access_token')
            ->assertJsonMissingPath('refresh_token');

        $this->assertSame($sessions, AuthSession::query()->where('user_id', $user->id)->count());
    }

    public function test_an_anonymous_resend_never_kills_the_pending_link(): void
    {
        $user = $this->makeUser();
        $oldEmail = $user->email;
        $token = $this->requestChange($this->tokenDevice($this->tokenLogin($user)['token']), 'new@example.test');
        $expiry = OneTimeToken::query()->where('user_id', $user->id)->where('type', 'email_change')->value('expires_at');

        $anonymous = ['jar' => []];
        foreach ([1, 2] as $attempt) {
            $this->send($anonymous, 'POST', '/auth/v1/resend', ['email' => $oldEmail, 'type' => 'email_change'])->assertOk()->assertExactJson([]);
            $this->app->terminate();
        }

        // A link left again, to the new address only, and it lives no longer than the first.
        Notification::assertSentOnDemandTimes(EmailChangeNotification::class, 3);
        $this->assertSame(
            [(string) $expiry],
            OneTimeToken::query()->where('user_id', $user->id)->where('type', 'email_change')->pluck('expires_at')->map(fn ($value): string => (string) $value)->unique()->values()->all(),
            'a resend never extends the pending change',
        );

        $this->send($anonymous, 'POST', '/auth/v1/verify', ['type' => 'email_change', 'token_hash' => $token])->assertOk();
        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->assertSame(0, OneTimeToken::query()->where('user_id', $user->id)->whereNull('used_at')->count(), 'the other links died with the change');
    }

    public function test_resends_of_a_pending_change_are_bounded(): void
    {
        $user = $this->makeUser();
        $this->requestChange($this->tokenDevice($this->tokenLogin($user)['token']), 'new@example.test');

        for ($attempt = 0; $attempt < 8; $attempt++) {
            app(EmailChangeService::class)->resend($user);
        }

        $this->assertLessThanOrEqual(5, OneTimeToken::query()->where('user_id', $user->id)->where('type', 'email_change')->count());
    }

    // ------------------------------------------------------------------
    // E-mails asked from one address
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: array<string, string>}>
     */
    public static function mailEndpoints(): array
    {
        return [
            'recover' => ['/auth/v1/recover', []],
            'resend' => ['/auth/v1/resend', ['type' => 'signup']],
            'otp by e-mail' => ['/auth/v1/otp', []],
            'magic link' => ['/auth/v1/magiclink', []],
        ];
    }

    /**
     * @param  array<string, string>  $body
     */
    #[DataProvider('mailEndpoints')]
    public function test_one_address_cannot_ask_e_mails_for_many_accounts(string $uri, array $body): void
    {
        $anonymous = ['jar' => []];

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->assertNotSame(429, $this->send($anonymous, 'POST', $uri, $body + ['email' => "victim{$attempt}@example.test"])->getStatusCode(), "request {$attempt}");
        }

        $this->send($anonymous, 'POST', $uri, $body + ['email' => 'one-more@example.test'])->assertStatus(429);
    }

    /**
     * The token of the link mailed to the new address.
     *
     * @param  array<string, mixed>  $device
     */
    private function requestChange(array $device, string $email): string
    {
        $this->send($device, 'PUT', '/auth/v1/user', ['email' => $email])->assertOk();
        $this->app->terminate();

        $url = null;
        Notification::assertSentOnDemand(EmailChangeNotification::class, function (EmailChangeNotification $mail) use (&$url): bool {
            $url = $mail->url;

            return true;
        });
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

        return (string) $query['token'];
    }

    private function lastCode(): string
    {
        preg_match('/\b(\d{6})\b/', $this->sent[array_key_last($this->sent)][1], $matches);

        return $matches[1];
    }
}
