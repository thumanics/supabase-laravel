<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\sendEmailNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use SupabaseLaravel\Auth\Models\FlowState;
use SupabaseLaravel\Auth\Models\OneTimeToken;
use SupabaseLaravel\Auth\Notifications\EmailChangeNotification;
use SupabaseLaravel\Auth\Notifications\MagicLinkNotification;
use SupabaseLaravel\Auth\Services\Jwt;
use SupabaseLaravel\Auth\Services\KeyManager;

/**
 * The PKCE flow of GoTrue (supabase-js `flowType: 'pkce'`): a sign-in
 * started with `code_challenge` ends with `?code=` in the redirect, traded
 * with its verifier at POST /auth/v1/token?grant_type=pkce.
 */
class PkceFlowTest extends AuthTestCase
{
    private const LANDING = 'http://localhost:4200/welcome';

    private string $verifier = '';

    private string $challenge = '';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://api.example.test',
            'supabase-auth.redirect_allow_list' => [self::SPA_ORIGIN],
            'supabase-auth.magic_link.redirect' => self::SPA_ORIGIN.'/auth/magic-link',
        ]);

        $this->verifier = KeyManager::base64url(random_bytes(48));
        $this->challenge = KeyManager::base64url(hash('sha256', $this->verifier, true));
    }

    public function test_a_magic_link_asked_with_a_challenge_ends_with_a_code_traded_once_with_its_verifier(): void
    {
        $user = $this->makeUser();

        $this->postJson('/auth/v1/magiclink?redirect_to='.urlencode(self::LANDING), [
            'email' => $user->email,
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 'S256',
        ])->assertOk();

        $this->assertDatabaseHas('auth_flow_states', ['user_id' => $user->id, 'authentication_method' => 'magiclink', 'code_challenge_method' => 's256']);

        // The link opens GET /auth/v1/verify (GoTrue verifyGet), not the front-end page.
        $link = $this->magicLink($user);
        $this->assertStringStartsWith('https://api.example.test/auth/v1/verify?', $link);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $this->assertSame(self::LANDING, $query['redirect_to']);

        $code = $this->codeOf($this->get('/auth/v1/verify?'.http_build_query($query)));
        $this->assertNotNull(FlowState::query()->sole()->auth_code_issued_at);

        // The link is spent: opening it again is refused, in the fragment and the query.
        $location = (string) $this->get('/auth/v1/verify?'.http_build_query($query))->assertStatus(303)->headers->get('Location');
        $this->assertStringContainsString('error_code=otp_expired', $location);

        // A wrong verifier.
        $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => KeyManager::base64url(random_bytes(48))])
            ->assertStatus(400)
            ->assertJsonPath('error_code', 'bad_code_verifier')
            ->assertJsonPath('msg', 'code challenge does not match previously saved code verifier');

        $session = $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => $this->verifier])
            ->assertOk()
            ->assertJsonStructure(['access_token', 'refresh_token', 'expires_in', 'expires_at', 'token_type', 'user'])
            ->assertJsonPath('user.id', $user->id)
            ->json();
        $this->assertSame('otp', app(Jwt::class)->decode($session['access_token'])['amr'][0]['method']);

        // Single use.
        $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => $this->verifier])
            ->assertStatus(404)
            ->assertJsonPath('error_code', 'flow_state_not_found');
        $this->assertDatabaseCount('auth_flow_states', 0);
    }

    public function test_the_code_expires_and_a_plain_challenge_is_accepted(): void
    {
        $user = $this->makeUser();

        $this->postJson('/auth/v1/otp', ['email' => $user->email, 'code_challenge' => $this->verifier, 'code_challenge_method' => 'plain'])->assertOk();
        parse_str((string) parse_url($this->magicLink($user), PHP_URL_QUERY), $query);
        // An origin off the allow-list: the default page, as GoTrue falls back to its SITE_URL.
        $this->assertSame(self::SPA_ORIGIN.'/auth/magic-link', $query['redirect_to']);

        $code = $this->codeOf($this->get('/auth/v1/verify?'.http_build_query($query)), self::SPA_ORIGIN.'/auth/magic-link');

        $this->travel(301)->seconds();
        $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => $this->verifier])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'flow_state_expired');
        $this->travelBack();

        // Another link, exchanged in time.
        $this->postJson('/auth/v1/otp', ['email' => $user->email, 'code_challenge' => $this->verifier, 'code_challenge_method' => 'plain'])->assertOk();
        parse_str((string) parse_url($this->magicLink($user), PHP_URL_QUERY), $query);
        $code = $this->codeOf($this->get('/auth/v1/verify?'.http_build_query($query)), self::SPA_ORIGIN.'/auth/magic-link');

        $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => $this->verifier])->assertOk();
    }

    public function test_the_challenge_and_the_grant_are_validated_like_gotrue(): void
    {
        $user = $this->makeUser();

        $this->postJson('/auth/v1/magiclink', ['email' => $user->email, 'code_challenge' => $this->challenge])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'validation_failed')
            ->assertJsonPath('errors.code_challenge.0', 'PKCE flow requires code_challenge_method and code_challenge');
        $this->postJson('/auth/v1/magiclink', ['email' => 'b@example.test', 'code_challenge_method' => 's256'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code_challenge_method.0', 'PKCE flow requires code_challenge_method and code_challenge');
        $this->postJson('/auth/v1/magiclink', ['email' => 'c@example.test', 'code_challenge' => 'short', 'code_challenge_method' => 's256'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code_challenge.0', 'code challenge has to be between 43 and 128 characters');
        $this->postJson('/auth/v1/magiclink', ['email' => 'd@example.test', 'code_challenge' => str_repeat('a', 42).'!', 'code_challenge_method' => 's256'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code_challenge.0', 'code challenge can only contain alphanumeric characters, hyphens, periods, underscores and tildes');
        $this->postJson('/auth/v1/recover', ['email' => $user->email, 'code_challenge' => $this->challenge, 'code_challenge_method' => 'md5'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code_challenge_method.0', 'unsupported code_challenge method "md5"');
        $this->assertDatabaseCount('auth_flow_states', 0);

        $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => 'x'])
            ->assertStatus(400)
            ->assertJsonPath('error_code', 'validation_failed')
            ->assertJsonPath('msg', 'invalid request: both auth code and code verifier should be non-empty');
        $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => 'unknown', 'code_verifier' => $this->verifier])
            ->assertStatus(404)
            ->assertJsonPath('error_code', 'flow_state_not_found')
            ->assertJsonPath('msg', 'invalid flow state, no valid flow state found');
    }

    public function test_without_a_challenge_the_link_ends_with_the_tokens_in_the_fragment(): void
    {
        $user = $this->makeUser();

        // A PKCE request, then one without a challenge: the last one wins.
        $this->postJson('/auth/v1/magiclink', ['email' => $user->email, 'code_challenge' => $this->challenge, 'code_challenge_method' => 's256'])->assertOk();
        $this->postJson('/auth/v1/magiclink', ['email' => $user->email])->assertOk();
        $this->assertDatabaseCount('auth_flow_states', 0);

        $link = $this->magicLink($user);
        $this->assertStringStartsWith(self::SPA_ORIGIN.'/auth/magic-link?', $link);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        $location = (string) $this->get('/auth/v1/verify?'.http_build_query(['token' => $query['token'], 'type' => 'magiclink', 'redirect_to' => self::LANDING]))
            ->assertStatus(303)
            ->headers->get('Location');

        $this->assertStringStartsWith(self::LANDING.'#', $location);
        parse_str((string) parse_url($location, PHP_URL_FRAGMENT), $fragment);
        $this->assertSame('bearer', $fragment['token_type']);
        $this->assertSame('magiclink', $fragment['type']);
        $this->assertSame((string) $user->id, (string) app(Jwt::class)->decode($fragment['access_token'])['sub']);
        $this->assertNotEmpty($fragment['refresh_token']);
    }

    public function test_a_recovery_asked_with_a_challenge_ends_with_a_code(): void
    {
        $user = $this->makeUser();

        $this->postJson('/auth/v1/recover?redirect_to='.urlencode(self::LANDING), [
            'email' => $user->email,
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 's256',
        ])->assertOk()->assertExactJson([]);
        $this->assertDatabaseHas('auth_flow_states', ['user_id' => $user->id, 'authentication_method' => 'recovery']);

        $token = $this->mailedToken($user, 'reset_password');

        $code = $this->codeOf($this->get('/auth/v1/verify?'.http_build_query([
            'type' => 'recovery', 'token' => $token, 'email' => $user->email, 'redirect_to' => self::LANDING,
        ])));

        $session = $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => $this->verifier])->assertOk()->json();
        $this->assertSame('recovery', app(Jwt::class)->decode($session['access_token'])['amr'][0]['method']);

        // A recovery asked again without a challenge forgets the flow.
        $this->postJson('/auth/v1/recover', ['email' => $user->email, 'code_challenge' => $this->challenge, 'code_challenge_method' => 's256'])->assertOk();
        $this->postJson('/auth/v1/recover', ['email' => $user->email])->assertOk();
        $this->assertDatabaseCount('auth_flow_states', 0);
    }

    public function test_a_sign_up_confirmed_through_the_link_ends_with_a_code(): void
    {
        $this->postJson('/auth/v1/signup', [
            'email' => 'grace@example.test',
            'password' => 'Zk9!vQ2#Lm7@xR4w',
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 's256',
        ])->assertOk()->assertJsonMissingPath('access_token');

        $user = User::query()->where('email', 'grace@example.test')->sole();
        $this->assertDatabaseHas('auth_flow_states', ['user_id' => $user->id, 'authentication_method' => 'email/signup']);

        // A confirmation link of the package (one-time token of the magic link).
        $plain = KeyManager::base64url(random_bytes(32));
        OneTimeToken::query()->create([
            'user_id' => $user->id,
            'type' => OneTimeToken::MAGIC_LINK,
            'token_hash' => hash('sha256', $plain),
            'relates_to' => $user->email,
            'expires_at' => now()->addMinutes(15),
        ]);

        $code = $this->codeOf($this->get('/auth/v1/verify?'.http_build_query(['type' => 'signup', 'token' => $plain, 'redirect_to' => self::LANDING])));
        $this->assertNotNull($user->refresh()->email_verified_at);

        $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => $this->verifier])
            ->assertOk()
            ->assertJsonPath('user.email', 'grace@example.test')
            ->assertJsonPath('user.is_anonymous', false);
    }

    public function test_the_confirmation_e_mail_of_a_pkce_sign_up_opens_the_gotrue_link_and_ends_with_a_code(): void
    {
        $this->postJson('/auth/v1/signup?redirect_to='.urlencode(self::LANDING), [
            'email' => 'linus@example.test',
            'password' => 'Zk9!vQ2#Lm7@xR4w',
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 's256',
        ])->assertOk()->assertJsonMissingPath('access_token');

        $user = User::query()->where('email', 'linus@example.test')->sole();
        $nonce = $user->email_verification_nonce;
        $link = $this->mailedUrl($user, 'verify_email');

        // GoTrue: {API}/auth/v1/verify?token&type=signup&redirect_to, followed as mailed.
        $this->assertStringStartsWith('https://api.example.test/auth/v1/verify?', $link);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $this->assertSame('signup', $query['type']);
        $this->assertSame(self::LANDING, $query['redirect_to']);
        $this->assertLessThanOrEqual(255, strlen($query['token']));

        $code = $this->codeOf($this->get($this->pathOf($link)));

        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertNotSame($nonce, $user->email_verification_nonce, 'the nonce of the account is replaced');

        // Single use.
        $location = (string) $this->get($this->pathOf($link))->assertStatus(303)->headers->get('Location');
        $this->assertStringContainsString('error_code=otp_expired', $location);

        $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => $this->verifier])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.email', 'linus@example.test');
        $this->assertDatabaseCount('auth_flow_states', 0);
    }

    public function test_the_confirmation_token_of_a_pkce_link_expires_and_cannot_be_altered(): void
    {
        config(['auth.verification.expire' => 30]);

        $this->postJson('/auth/v1/signup?redirect_to='.urlencode('https://evil.example/steal'), [
            'email' => 'joan@example.test',
            'password' => 'Zk9!vQ2#Lm7@xR4w',
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 's256',
        ])->assertOk();

        $user = User::query()->where('email', 'joan@example.test')->sole();
        $link = $this->mailedUrl($user, 'verify_email');
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        // An address off the allow list: the default page.
        $this->assertSame(self::SPA_ORIGIN.'/auth/magic-link', $query['redirect_to']);

        // A later end of validity, with the signature of the original token.
        [$id, $expires, $nonce, $signature] = explode('.', $query['token']);
        $forged = implode('.', [$id, (string) ((int) $expires + 3600), $nonce, $signature]);
        $location = (string) $this->get('/auth/v1/verify?'.http_build_query(['token' => $forged] + $query))->assertStatus(303)->headers->get('Location');
        $this->assertStringContainsString('error_code=otp_expired', $location);

        $this->travel(31)->minutes();
        $location = (string) $this->get($this->pathOf($link))->assertStatus(303)->headers->get('Location');
        $this->assertStringContainsString('error_code=otp_expired', $location);
        $this->assertStringNotContainsString('?code=', $location);
        $this->assertNull($user->refresh()->email_verified_at);
        $this->travelBack();

        // In time, with a redirect_to rewritten in the link: checked again, never the foreign origin.
        $location = (string) $this->get('/auth/v1/verify?'.http_build_query(['redirect_to' => 'https://evil.example/steal'] + $query))->assertStatus(303)->headers->get('Location');
        $this->assertStringStartsWith(self::SPA_ORIGIN.'/auth/magic-link?code=', $location);
        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_the_confirmation_token_of_the_application_is_accepted_by_post_verify(): void
    {
        $this->postJson('/auth/v1/signup', [
            'email' => 'barbara@example.test',
            'password' => 'Zk9!vQ2#Lm7@xR4w',
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 's256',
        ])->assertOk();

        $user = User::query()->where('email', 'barbara@example.test')->sole();
        parse_str((string) parse_url($this->mailedUrl($user, 'verify_email'), PHP_URL_QUERY), $query);

        $this->postJson('/auth/v1/verify', ['type' => 'signup', 'token' => $query['token'], 'email' => 'someone@example.test'])
            ->assertStatus(401);

        $this->postJson('/auth/v1/verify', ['type' => 'signup', 'token_hash' => $query['token']])
            ->assertOk()
            ->assertJsonStructure(['access_token', 'refresh_token'])
            ->assertJsonPath('user.id', $user->id);
        $this->assertNotNull($user->refresh()->email_verified_at);

        $this->postJson('/auth/v1/verify', ['type' => 'signup', 'token_hash' => $query['token']])->assertStatus(401);
    }

    public function test_without_a_challenge_the_e_mails_keep_the_links_of_the_front(): void
    {
        $this->postJson('/auth/v1/signup?redirect_to='.urlencode(self::LANDING), [
            'email' => 'ken@example.test',
            'password' => 'Zk9!vQ2#Lm7@xR4w',
        ])->assertOk();

        $user = User::query()->where('email', 'ken@example.test')->sole();
        $front = rtrim((string) config('app.url_frontend'), '/');
        $this->assertStringStartsWith($front, $this->mailedUrl($user, 'verify_email'));
        $this->assertStringNotContainsString('/auth/v1/verify', $this->mailedUrl($user, 'verify_email'));
        $this->assertDatabaseCount('auth_flow_states', 0);

        // A confirmation resent with a challenge: the GoTrue link; resent without: the front again.
        $this->postJson('/auth/v1/resend?redirect_to='.urlencode(self::LANDING), ['type' => 'signup', 'email' => $user->email, 'code_challenge' => $this->challenge, 'code_challenge_method' => 's256'])->assertOk();
        $link = $this->mailedUrl($user, 'verify_email');
        $this->assertStringStartsWith('https://api.example.test/auth/v1/verify?', $link);
        $this->assertStringContainsString('redirect_to='.urlencode(self::LANDING), $link);

        $this->postJson('/auth/v1/resend', ['type' => 'signup', 'email' => $user->email])->assertOk();
        $this->assertStringStartsWith($front, $this->mailedUrl($user, 'verify_email'));

        $verified = $this->makeUser();
        $this->postJson('/auth/v1/recover', ['email' => $verified->email])->assertOk();
        $this->assertStringStartsWith($front, $this->mailedUrl($verified, 'reset_password'));

        // The routes of the front never mail a GoTrue link, even while a flow is pending.
        $this->postJson('/auth/v1/recover', ['email' => $verified->email, 'code_challenge' => $this->challenge, 'code_challenge_method' => 's256'])->assertOk();
        $this->assertStringStartsWith('https://api.example.test/auth/v1/verify?', $this->mailedUrl($verified, 'reset_password'));
        $this->postJson('/api/forgot-password', ['email' => $verified->email]);
        $this->assertStringStartsWith($front, $this->mailedUrl($verified, 'reset_password'));
    }

    public function test_the_recovery_flow_lives_as_long_as_the_reset_link_of_the_application(): void
    {
        $this->freezeSecond();
        $minutes = (int) config('app.time_expiration_token');
        $this->assertSame($minutes * 60, config('supabase-auth.pkce.recovery_ttl_seconds'));
        $this->assertGreaterThan((int) config('auth.passwords.users.expire'), $minutes);

        $user = $this->makeUser();

        $this->postJson('/auth/v1/recover?redirect_to='.urlencode(self::LANDING), [
            'email' => $user->email,
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 's256',
        ])->assertOk();

        $flow = FlowState::query()->where('user_id', $user->id)->where('authentication_method', 'recovery')->sole();
        $this->assertTrue($flow->expires_at->equalTo(now()->addMinutes($minutes)));

        // Past the broker's lifetime, the link of the application still ends with a code.
        $link = $this->mailedUrl($user, 'reset_password');
        $this->travel((int) config('auth.passwords.users.expire') + 30)->minutes();

        $code = $this->codeOf($this->get($this->pathOf($link)));
        $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => $this->verifier])->assertOk();
        $this->travelBack();
    }

    public function test_the_recovery_e_mail_of_a_pkce_flow_opens_a_session_that_changes_the_password(): void
    {
        $user = $this->makeUser();

        $this->postJson('/auth/v1/recover?redirect_to='.urlencode(self::LANDING), [
            'email' => $user->email,
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 's256',
        ])->assertOk();

        $link = $this->mailedUrl($user, 'reset_password');
        $this->assertStringStartsWith('https://api.example.test/auth/v1/verify?', $link);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $this->assertSame('recovery', $query['type']);
        $this->assertSame($user->email, $query['email']);
        $this->assertSame(self::LANDING, $query['redirect_to']);

        $code = $this->codeOf($this->get($this->pathOf($link)));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

        $session = $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => $this->verifier])->assertOk()->json();
        $this->assertSame('recovery', app(Jwt::class)->decode($session['access_token'])['amr'][0]['method']);

        $device = $this->tokenDevice($session['access_token']);
        $this->send($device, 'PUT', '/auth/v1/user', ['password' => 'Nw8$hT3!pQ6&zK1m'])->assertOk();
        $this->postJson('/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => 'Nw8$hT3!pQ6&zK1m'])->assertOk();

        // The link is spent.
        $location = (string) $this->get($this->pathOf($link))->assertStatus(303)->headers->get('Location');
        $this->assertStringContainsString('error_code=otp_expired', $location);

        // An address off the allow list is never put in the link.
        $this->postJson('/auth/v1/recover?redirect_to='.urlencode('https://evil.example/steal'), [
            'email' => $user->email,
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 's256',
        ])->assertOk();
        parse_str((string) parse_url($this->mailedUrl($user, 'reset_password'), PHP_URL_QUERY), $query);
        $this->assertSame(self::SPA_ORIGIN.'/auth/magic-link', $query['redirect_to']);
    }

    public function test_a_confirmation_resent_with_a_challenge_starts_a_signup_flow(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['email_verified_at' => null])->saveQuietly();

        $this->postJson('/auth/v1/resend', ['type' => 'signup', 'email' => $user->email, 'code_challenge' => $this->challenge, 'code_challenge_method' => 's256'])
            ->assertOk()
            ->assertExactJson([]);

        $this->assertDatabaseHas('auth_flow_states', ['user_id' => $user->id, 'authentication_method' => 'email/signup', 'auth_code_hash' => null]);
    }

    public function test_an_address_change_followed_in_a_browser_lands_with_a_message(): void
    {
        $user = $this->makeUser();
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);

        $this->send($device, 'PUT', '/auth/v1/user', ['email' => 'new@example.test'])->assertOk();

        $url = null;
        Notification::assertSentOnDemand(EmailChangeNotification::class, function (EmailChangeNotification $mail) use (&$url): bool {
            $url = $mail->url;

            return true;
        });
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

        $location = (string) $this->get('/auth/v1/verify?'.http_build_query($query + ['redirect_to' => self::LANDING]))
            ->assertStatus(303)
            ->headers->get('Location');

        $this->assertStringStartsWith(self::LANDING.'#', $location);
        parse_str((string) parse_url($location, PHP_URL_FRAGMENT), $fragment);
        $this->assertSame('email_change', $fragment['type']);
        $this->assertNotEmpty($fragment['message']);
        $this->assertArrayNotHasKey('access_token', $fragment);
        $this->assertSame('new@example.test', $user->refresh()->email);
    }

    public function test_an_oauth_account_returned_without_a_challenge_lands_with_the_tokens_in_the_fragment(): void
    {
        config([
            'supabase-auth.external.providers' => ['github'],
            'services.github' => ['client_id' => 'id', 'client_secret' => 'secret', 'redirect' => 'https://api.example.test/auth/v1/callback/github'],
        ]);
        $user = $this->makeUser();
        $this->app->bind('supabase-auth.external.resolver', fn () => fn (): User => $user);

        $authorize = $this->getJson('/auth/v1/authorize?'.http_build_query(['provider' => 'github', 'redirect_to' => self::LANDING]))->assertOk();
        parse_str((string) parse_url((string) $authorize->json('url'), PHP_URL_QUERY), $query);
        $this->assertDatabaseCount('auth_flow_states', 0);

        $driver = Mockery::mock();
        $driver->shouldReceive('stateless')->andReturnSelf();
        $driver->shouldReceive('user')->andReturn(new SocialiteUser);
        Socialite::shouldReceive('driver')->with('github')->andReturn($driver);

        $location = (string) $this->withCredentials()->withUnencryptedCookie('oauth_state', $query['state'])
            ->get('/auth/v1/callback/github?code=abc&state='.$query['state'])
            ->assertStatus(303)
            ->headers->get('Location');

        $this->assertStringStartsWith(self::LANDING.'#', $location);
        parse_str((string) parse_url($location, PHP_URL_FRAGMENT), $fragment);
        $this->assertSame((string) $user->id, (string) app(Jwt::class)->decode($fragment['access_token'])['sub']);
        $this->assertSame('oauth', app(Jwt::class)->decode($fragment['access_token'])['amr'][0]['method']);
    }

    public function test_a_blocked_account_gets_no_session_from_its_code(): void
    {
        $user = $this->makeUser();

        $this->postJson('/auth/v1/magiclink?redirect_to='.urlencode(self::LANDING), ['email' => $user->email, 'code_challenge' => $this->challenge, 'code_challenge_method' => 's256'])->assertOk();
        parse_str((string) parse_url($this->magicLink($user), PHP_URL_QUERY), $query);
        $code = $this->codeOf($this->get('/auth/v1/verify?'.http_build_query($query)));

        $user->forceFill(['is_blocked' => true])->saveQuietly();

        $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => $this->verifier])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'user_banned');
    }

    public function test_an_oauth_sign_in_started_with_a_challenge_ends_with_a_code(): void
    {
        config([
            'supabase-auth.external.providers' => ['github'],
            'services.github' => ['client_id' => 'id', 'client_secret' => 'secret', 'redirect' => 'https://api.example.test/auth/v1/callback/github'],
        ]);
        $user = $this->makeUser();
        // The resolver of the application returns the account it found.
        $this->app->bind('supabase-auth.external.resolver', fn () => fn (): User => $user);

        $authorize = $this->getJson('/auth/v1/authorize?'.http_build_query([
            'provider' => 'github',
            'redirect_to' => self::LANDING,
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 's256',
        ]))->assertOk();
        parse_str((string) parse_url((string) $authorize->json('url'), PHP_URL_QUERY), $query);
        $this->assertDatabaseHas('auth_flow_states', ['user_id' => null, 'authentication_method' => 'oauth', 'provider_type' => 'github']);

        $driver = Mockery::mock();
        $driver->shouldReceive('stateless')->andReturnSelf();
        $driver->shouldReceive('user')->andReturn(new SocialiteUser);
        Socialite::shouldReceive('driver')->with('github')->andReturn($driver);

        $callback = $this->withCredentials()->withUnencryptedCookie('oauth_state', $query['state'])
            ->get('/auth/v1/callback/github?code=abc&state='.$query['state']);
        $code = $this->codeOf($callback);

        $this->postJson('/auth/v1/token?grant_type=pkce', ['auth_code' => $code, 'code_verifier' => $this->verifier])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    private function magicLink(User $user): string
    {
        $urls = Notification::sent($user, MagicLinkNotification::class)->map(fn (MagicLinkNotification $mail): string => $mail->url);
        $this->assertNotEmpty($urls->all(), 'no magic link was sent');

        return (string) $urls->last();
    }

    /**
     * The link of the last e-mail of this type sent to the account.
     */
    private function mailedUrl(User $user, string $type): string
    {
        $urls = Notification::sent($user, sendEmailNotification::class, fn (sendEmailNotification $mail): bool => $mail->type === $type)
            ->map(fn (sendEmailNotification $mail): string => (string) $mail->verificationUrl);
        $this->assertNotEmpty($urls->all(), "no {$type} e-mail was sent");

        return (string) $urls->last();
    }

    /**
     * The path and query of a link built on `app.url`, for the test client.
     */
    private function pathOf(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH).'?'.(string) parse_url($url, PHP_URL_QUERY);
    }

    private function mailedToken(User $user, string $type): string
    {
        $urls = Notification::sent($user, sendEmailNotification::class, fn (sendEmailNotification $mail): bool => $mail->type === $type)
            ->map(fn (sendEmailNotification $mail): string => (string) $mail->verificationUrl);
        $this->assertNotEmpty($urls->all(), "no {$type} e-mail was sent");
        parse_str((string) parse_url((string) $urls->last(), PHP_URL_QUERY), $query);

        return (string) $query['token'];
    }

    /**
     * The `code` of the redirect to `$landing` (303, no token in the fragment).
     */
    private function codeOf(TestResponse $response, string $landing = self::LANDING): string
    {
        $response->assertStatus(303);
        $location = (string) $response->headers->get('Location');

        $this->assertStringStartsWith($landing.'?code=', $location);
        $this->assertStringNotContainsString('access_token', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return (string) $query['code'];
    }
}
