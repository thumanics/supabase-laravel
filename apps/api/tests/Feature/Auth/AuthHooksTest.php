<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\AuthHook;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\AuthHooks\AuthHooks;
use App\Services\AuthHooks\HookedSmsSender;
use App\Services\AuthHooks\HttpHookRunner;
use App\Services\Sms\SmsRateLimited;
use App\Services\Studio\LogDrains\HostResolver;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use App\Services\Vault\Vault;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Auth\Contracts\SmsSender;
use SupabaseLaravel\Auth\Events\CreatingUser;
use SupabaseLaravel\Auth\Exceptions\SmsDeliveryFailed;
use SupabaseLaravel\Auth\Models\AuthSession;

/**
 * Auth hooks: each hook point with its two implementations (a PostgreSQL
 * function created by the test, a webhook served by Http::fake), what a
 * failure does (refuse or let through), the signature of a webhook, the
 * addresses a webhook may not have, and the studio screen behind them.
 */
class AuthHooksTest extends AuthTestCase
{
    private const WEBHOOK = 'https://hooks.example.test/auth';

    /** The address every host name resolves to. */
    private string $resolved = '93.184.216.34';

    /** What the webhook answers: Http::fake keeps its first stub, so the stub asks here. */
    private ?\Closure $answer = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['supabase-auth.hibp.enabled' => false]);

        Http::fake([self::WEBHOOK => fn (Request $request) => $this->answer !== null ? ($this->answer)($request) : Http::response('not expected', 500)]);

        // No real DNS in tests.
        $this->app->instance(HostResolver::class, new class(fn (): string => $this->resolved) implements HostResolver
        {
            public function __construct(private readonly \Closure $address) {}

            public function resolve(string $host): array
            {
                return [($this->address)()];
            }
        });
    }

    // ---- before_user_created ------------------------------------------------

    public function test_a_postgres_function_refuses_a_sign_up_with_its_message(): void
    {
        DB::unprepared(<<<'SQL'
            create function public.hook_signup(event jsonb) returns jsonb language sql as $$
                select case when event -> 'user' ->> 'email' like '%@blocked.test'
                    then jsonb_build_object('decision', 'reject', 'message', 'This domain cannot sign up.')
                    else '{}'::jsonb end
            $$;
            SQL);
        $this->hook(AuthHooks::BEFORE_USER_CREATED, AuthHook::TYPE_POSTGRES, 'public.hook_signup');

        $this->postJson('/api/register', $this->registration('eve@blocked.test'))
            ->assertStatus(403)
            ->assertJsonPath('error', 'hook_rejected')
            ->assertJsonPath('message', 'This domain cannot sign up.');
        $this->assertDatabaseMissing('users', ['email' => 'eve@blocked.test']);

        $this->postJson('/api/register', $this->registration('ada@allowed.test'))->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'ada@allowed.test']);
    }

    public function test_a_webhook_refuses_a_sign_up_and_its_signature_can_be_verified(): void
    {
        $secret = $this->hook(AuthHooks::BEFORE_USER_CREATED, AuthHook::TYPE_HTTP, self::WEBHOOK);
        $this->answer = fn () => Http::response(['error' => ['http_code' => 422, 'message' => 'Not on the guest list.']]);

        $this->postJson('/api/register', $this->registration('eve@example.test'))
            ->assertStatus(422)
            ->assertJsonPath('error', 'hook_rejected')
            ->assertJsonPath('message', 'Not on the guest list.');
        $this->assertDatabaseMissing('users', ['email' => 'eve@example.test']);

        Http::assertSent(function (Request $request) use ($secret): bool {
            $id = $request->header('webhook-id')[0] ?? '';
            $timestamp = $request->header('webhook-timestamp')[0] ?? '';
            $body = $request->body();
            $event = json_decode($body, true);

            // Recomputed like a receiver does: HMAC-SHA256 of `id.timestamp.body`
            // with the base64 part of the secret.
            $expected = 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", (string) base64_decode(substr($secret, 6), true), true));

            return $request->url() === self::WEBHOOK
                && $id !== '' && abs(time() - (int) $timestamp) < 60
                && hash_equals($expected, $request->header('webhook-signature')[0] ?? '')
                && $event['user']['email'] === 'eve@example.test'
                && $event['metadata']['name'] === 'before_user_created'
                && ! str_contains($body, 'password')
                && ! str_contains($body, self::PASSWORD);
        });
    }

    public function test_the_just_in_time_account_of_a_single_sign_on_asks_the_hook_too(): void
    {
        $this->hook(AuthHooks::BEFORE_USER_CREATED, AuthHook::TYPE_HTTP, self::WEBHOOK);
        $this->answer = fn () => Http::response(['decision' => 'reject', 'message' => 'No.']);

        $event = new CreatingUser('grace@corp.example', 'sso', ['first_name' => 'Grace']);
        event($event);

        $this->assertSame('No.', $event->refusal);
        Http::assertSent(fn (Request $request): bool => $request['user'] === ['email' => 'grace@corp.example', 'first_name' => 'Grace', 'provider' => 'sso']);
    }

    // ---- custom_access_token ------------------------------------------------

    public function test_a_postgres_function_adds_claims_and_cannot_touch_the_protected_ones(): void
    {
        DB::unprepared(<<<'SQL'
            create function public.hook_claims(event jsonb) returns jsonb language sql as $$
                select jsonb_build_object('claims', (event -> 'claims') - 'email' || jsonb_build_object(
                    'tenant', 'acme', 'db_role', current_user::text,
                    'sub', '1', 'role', 'service_role', 'aud', 'other', 'iss', 'https://evil.test',
                    'exp', 9999999999, 'iat', 1, 'session_id', 'forged', 'aal', 'aal2'
                ))
            $$;
            SQL);
        $this->hook(AuthHooks::CUSTOM_ACCESS_TOKEN, AuthHook::TYPE_POSTGRES, 'public.hook_claims');

        $user = $this->makeUser();
        $login = $this->tokenLogin($user);
        $claims = $this->claims($login['token']);

        $this->assertSame('acme', $claims['tenant']);
        // The function ran as the dedicated role, not as the connection role.
        $this->assertSame('supabase_auth_admin', $claims['db_role']);

        $this->assertSame((string) $user->id, $claims['sub']);
        $this->assertSame('authenticated', $claims['role']);
        $this->assertSame(config('supabase-auth.jwt.audience', 'authenticated'), $claims['aud']);
        $this->assertSame(config('supabase-auth.jwt.issuer'), $claims['iss']);
        $this->assertSame('aal1', $claims['aal']);
        $this->assertNotSame('forged', $claims['session_id']);
        $this->assertLessThan(time() + 7200, $claims['exp']);
        $this->assertGreaterThan(time() - 60, $claims['iat']);
        // A claim the hook dropped stays: nothing is ever removed.
        $this->assertSame($user->email, $claims['email']);

        // The token still opens the API, and the role of the connection is back.
        $device = $this->tokenDevice($login['token']);
        $this->send($device, 'GET', '/auth/v1/user')->assertOk()->assertJsonPath('id', $user->id);
        $this->assertSame(DB::selectOne('select session_user as role')->role, DB::selectOne('select current_user as role')->role);

        // A refreshed token goes through the hook as well.
        $refreshed = $this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])->assertOk();
        $this->assertSame('acme', $this->claims((string) $refreshed->json('access_token'))['tenant']);
    }

    public function test_a_webhook_adds_claims_to_the_access_token(): void
    {
        $this->hook(AuthHooks::CUSTOM_ACCESS_TOKEN, AuthHook::TYPE_HTTP, self::WEBHOOK);
        $this->answer = fn (Request $request) => Http::response(['claims' => ['plan' => 'gold', 'role' => 'admin', 'sub' => 'someone-else']]);

        $user = $this->makeUser();
        $claims = $this->claims($this->tokenLogin($user)['token']);

        $this->assertSame('gold', $claims['plan']);
        $this->assertSame('authenticated', $claims['role']);
        $this->assertSame((string) $user->id, $claims['sub']);
        Http::assertSent(fn (Request $request): bool => $request['user_id'] === (string) $user->id && $request['claims']['sub'] === (string) $user->id);
    }

    public function test_a_hook_can_neither_add_nor_replace_the_claims_the_server_owns(): void
    {
        $forged = [
            'email' => 'admin@example.test',
            'app_metadata' => ['roles' => ['admin'], 'permissions' => ['users.view']],
            'user_metadata' => ['roles' => ['admin']],
            'is_anonymous' => true,
            'topics' => ['private-admin'],
            'amr' => [['method' => 'totp']],
            'scope' => 'all',
        ];
        $this->assertSame([], array_diff(array_keys($forged), AuthHooks::PROTECTED_CLAIMS));

        $this->hook(AuthHooks::CUSTOM_ACCESS_TOKEN, AuthHook::TYPE_HTTP, self::WEBHOOK);
        $this->answer = fn () => Http::response(['claims' => $forged + ['plan' => 'gold']]);

        $user = $this->makeUser();
        $claims = $this->claims($this->tokenLogin($user)['token']);

        $this->assertSame('gold', $claims['plan']);
        // Replaced: never. The address stays the one of the account.
        $this->assertSame($user->email, $claims['email']);
        // Replaced: never. The GoTrue claims keep what the server computed.
        $this->assertSame(['user'], $claims['app_metadata']['roles']);
        $this->assertArrayNotHasKey('permissions', $claims['app_metadata']);
        $this->assertSame([], $claims['user_metadata']);
        $this->assertFalse($claims['is_anonymous']);
        $this->assertSame(['password'], array_column($claims['amr'], 'method'));
        // Added: never. The server did not put them in the token, the hook cannot.
        foreach (['topics', 'scope'] as $name) {
            $this->assertArrayNotHasKey($name, $claims, $name);
        }
    }

    public function test_an_answer_of_a_webhook_larger_than_the_limit_is_a_failure(): void
    {
        config(['auth-hooks.max_response_bytes' => 1024]);
        $this->hook(AuthHooks::CUSTOM_ACCESS_TOKEN, AuthHook::TYPE_HTTP, self::WEBHOOK);

        // Announced (Content-Length), or only found out while reading.
        foreach ([['Content-Length' => '2048'], []] as $headers) {
            $this->answer = fn () => Http::response((string) json_encode(['claims' => ['pad' => str_repeat('a', 2000)]]), 200, $headers);

            $result = app(AuthHooks::class)->test(AuthHooks::CUSTOM_ACCESS_TOKEN);
            $this->assertFalse($result['ok']);
            $this->assertSame('invalid_response', $result['reason']);
            $this->assertStringContainsString('too large', (string) $result['detail']);
        }

        $this->answer = fn () => Http::response(['claims' => ['pad' => str_repeat('a', 500)]]);
        $this->assertTrue(app(AuthHooks::class)->test(AuthHooks::CUSTOM_ACCESS_TOKEN)['ok']);

        // On the wire the transfer itself is stopped: the client is told to
        // give up as soon as the announced or the received size passes the limit.
        $progress = null;
        Http::fake(['https://big.example.test/*' => function (Request $request, array $options) use (&$progress) {
            $progress = $options['progress'] ?? null;

            return Http::response(['claims' => []]);
        }]);
        $this->hook(AuthHooks::CUSTOM_ACCESS_TOKEN, AuthHook::TYPE_HTTP, 'https://big.example.test/auth');
        $this->assertTrue(app(AuthHooks::class)->test(AuthHooks::CUSTOM_ACCESS_TOKEN)['ok']);

        $this->assertIsCallable($progress);
        $this->assertFalse($progress(1024, 1024, 0, 0));
        $this->assertTrue($progress(0, 1025, 0, 0));

        $this->assertTrue(app(AuthHooks::class)->test(AuthHooks::CUSTOM_ACCESS_TOKEN)['ok']);
        $this->assertIsCallable($progress);
        $this->assertFalse($progress(0, 0, 0, 0));
        $this->assertTrue($progress(1025, 0, 0, 0));
    }

    public function test_a_compressed_answer_of_a_webhook_is_refused_and_no_decoding_is_asked_for(): void
    {
        $this->hook(AuthHooks::CUSTOM_ACCESS_TOKEN, AuthHook::TYPE_HTTP, 'https://packed.example.test/auth');
        $decode = null;
        $headers = [];
        Http::fake(['https://packed.example.test/*' => function (Request $request, array $options) use (&$decode, &$headers) {
            $decode = $options['decode_content'] ?? null;

            return Http::response(['claims' => []], 200, $headers);
        }]);

        // The size limit counts what was read: nothing is inflated afterwards.
        $this->assertTrue(app(AuthHooks::class)->test(AuthHooks::CUSTOM_ACCESS_TOKEN)['ok']);
        $this->assertFalse($decode);

        $headers = ['Content-Encoding' => 'gzip'];
        $result = app(AuthHooks::class)->test(AuthHooks::CUSTOM_ACCESS_TOKEN);
        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_response', $result['reason']);
        $this->assertStringContainsString('compressed', (string) $result['detail']);
    }

    public function test_a_failing_hook_refuses_the_token_by_default_and_lets_it_through_when_told_to(): void
    {
        Log::spy();
        $secret = $this->hook(AuthHooks::CUSTOM_ACCESS_TOKEN, AuthHook::TYPE_HTTP, self::WEBHOOK);
        $this->answer = fn () => Http::response('<html>stack trace of the receiver</html>', 500);
        $user = $this->makeUser();

        // Closed (the default of this hook): no token, a fixed message, no trace.
        $refused = $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => self::PASSWORD]);
        $refused->assertStatus(503)->assertJsonPath('error', 'hook_failed')->assertJsonMissingPath('access_token')->assertJsonMissingPath('trace')->assertJsonMissingPath('exception');
        $this->assertStringNotContainsString('stack trace', (string) $refused->getContent());

        // The failure is logged with its reason, never with the secret.
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'auth hook failed'
            && $context['hook'] === 'custom_access_token' && $context['reason'] === 'http_status'
            && ! str_contains((string) json_encode($context), $secret))->atLeast()->once();

        // An answer that is not the agreed one is a failure too.
        $this->answer = fn () => Http::response(['claims' => 'everything']);
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => self::PASSWORD])->assertStatus(503);

        // Open: the token is issued, without anything from the hook.
        $this->hook(AuthHooks::CUSTOM_ACCESS_TOKEN, AuthHook::TYPE_HTTP, self::WEBHOOK, AuthHook::ALLOW);
        $claims = $this->claims($this->tokenLogin($user)['token']);
        $this->assertSame((string) $user->id, $claims['sub']);
        $this->assertArrayNotHasKey('plan', $claims);
    }

    public function test_a_function_that_runs_too_long_is_stopped_and_the_request_goes_on(): void
    {
        DB::unprepared(<<<'SQL'
            create function public.hook_slow(event jsonb) returns jsonb language plpgsql as $$
            begin
                perform pg_sleep(3);
                return jsonb_build_object('claims', jsonb_build_object('late', true));
            end
            $$;
            SQL);
        $this->hook(AuthHooks::CUSTOM_ACCESS_TOKEN, AuthHook::TYPE_POSTGRES, 'public.hook_slow', AuthHook::DENY, 150);
        $user = $this->makeUser();

        $started = microtime(true);
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(503)->assertJsonPath('error', 'hook_failed');
        $this->assertLessThan(2.5, microtime(true) - $started);

        $result = app(AuthHooks::class)->test(AuthHooks::CUSTOM_ACCESS_TOKEN);
        $this->assertFalse($result['ok']);
        $this->assertSame('timeout', $result['reason']);

        // Only the call was rolled back: the transaction of the request is usable,
        // under its own role and its own timeout.
        $this->assertSame(1, User::query()->whereKey($user->id)->count());
        $this->assertSame(DB::selectOne('select session_user as role')->role, DB::selectOne('select current_user as role')->role);

        $this->hook(AuthHooks::CUSTOM_ACCESS_TOKEN, AuthHook::TYPE_POSTGRES, 'public.hook_slow', AuthHook::ALLOW, 150);
        $this->assertArrayNotHasKey('late', $this->claims($this->tokenLogin($user)['token']));
    }

    public function test_a_webhook_that_times_out_is_a_failure(): void
    {
        $this->hook(AuthHooks::CUSTOM_ACCESS_TOKEN, AuthHook::TYPE_HTTP, self::WEBHOOK, AuthHook::DENY, 300);
        $this->answer = fn () => throw new ConnectionException('cURL error 28: Operation timed out after 300 milliseconds');

        $result = app(AuthHooks::class)->test(AuthHooks::CUSTOM_ACCESS_TOKEN);

        $this->assertFalse($result['ok']);
        $this->assertSame('timeout', $result['reason']);
    }

    // ---- post_login ---------------------------------------------------------

    public function test_post_login_is_told_about_a_sign_in_and_only_refuses_when_configured_to(): void
    {
        $this->hook(AuthHooks::POST_LOGIN, AuthHook::TYPE_HTTP, self::WEBHOOK, AuthHook::ALLOW);
        $this->answer = fn () => Http::response(['decision' => 'reject', 'claims' => ['ignored' => true]]);
        $user = $this->makeUser();

        // A notification: whatever the hook answers, the sign-in stands.
        $login = $this->tokenLogin($user);
        Http::assertSent(fn (Request $request): bool => $request['metadata']['name'] === 'post_login'
            && $request['user']['id'] === (string) $user->id
            && is_string($request['session']['id']) && $request['session']['aal'] === 'aal1');
        $this->send($login, 'GET', '/auth/v1/user')->assertOk();

        // Failing, it lets the sign-in through by default.
        $this->answer = fn () => Http::response('down', 502);
        $this->tokenLogin($user);

        // Configured to refuse: no token, and the session it opened is revoked.
        $this->hook(AuthHooks::POST_LOGIN, AuthHook::TYPE_HTTP, self::WEBHOOK, AuthHook::DENY);
        $before = AuthSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->count();
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(503)->assertJsonPath('error', 'hook_failed')->assertJsonMissingPath('access_token');
        $this->assertSame($before, AuthSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->count());
        $this->assertTrue(AuthSession::query()->where('user_id', $user->id)->where('revoked_reason', 'auth_hook')->exists());

        // The same on a browser login: refused, and the cookies it may have
        // left open nothing (the session row behind them is revoked).
        $browser = ['jar' => []];
        $this->send($browser, 'POST', '/api/login', ['email' => $user->email, 'password' => self::PASSWORD, 'remember_me' => false])
            ->assertStatus(503)->assertJsonPath('error', 'hook_failed');
        $this->send($browser, 'GET', '/auth/v1/user')->assertStatus(401);
        $this->send($browser, 'GET', '/api/user-menus')->assertStatus(401);
    }

    public function test_post_login_as_a_postgres_function(): void
    {
        DB::unprepared(<<<'SQL'
            create table public.hook_logins (user_id text, session_id text);
            create function public.hook_login(event jsonb) returns jsonb language sql security definer as $$
                insert into public.hook_logins values (event -> 'user' ->> 'id', event -> 'session' ->> 'id') returning '{}'::jsonb
            $$;
            SQL);
        $this->hook(AuthHooks::POST_LOGIN, AuthHook::TYPE_POSTGRES, 'public.hook_login');
        $user = $this->makeUser();

        $this->tokenLogin($user);

        $this->assertSame([(string) $user->id], DB::table('hook_logins')->pluck('user_id')->all());
    }

    // ---- send_sms / send_email ----------------------------------------------

    public function test_send_sms_replaces_the_providers(): void
    {
        $this->hook(AuthHooks::SEND_SMS, AuthHook::TYPE_HTTP, self::WEBHOOK);
        $this->answer = fn () => Http::response(null, 204);

        app(SmsSender::class)->send('+221700000000', 'Your code is 123456');

        Http::assertSent(fn (Request $request): bool => $request['sms']['phone'] === '+221700000000' && $request['sms']['message'] === 'Your code is 123456');
        // The providers of Studio > SMS were not asked; the message is in the log, as sent by the hook.
        $this->assertSame([[HookedSmsSender::PROVIDER, SmsMessage::SENT]], SmsMessage::query()->get()->map(fn (SmsMessage $row): array => [$row->provider, $row->status])->all());

        // Failing, the message is refused (the default)...
        $this->answer = fn () => Http::response('no', 500);
        try {
            app(SmsSender::class)->send('+221700000000', 'Your code is 654321');
            $this->fail('The message should have been refused.');
        } catch (SmsDeliveryFailed $exception) {
            $this->assertStringNotContainsString('+221700000000', $exception->getMessage());
        }
        $this->assertSame(1, SmsMessage::query()->where('provider', HookedSmsSender::PROVIDER)->where('status', SmsMessage::FAILED)->count());

        // ... or handed to the providers when the hook lets failures through.
        $this->hook(AuthHooks::SEND_SMS, AuthHook::TYPE_HTTP, self::WEBHOOK, AuthHook::ALLOW);
        app(SmsSender::class)->send('+221700000000', 'Your code is 111111');
        // The same log entry, handed to the providers: one per message, three in all.
        $this->assertSame(3, SmsMessage::query()->count());
        $this->assertSame(1, SmsMessage::query()->where('provider', '!=', HookedSmsSender::PROVIDER)->count());
    }

    public function test_the_caps_and_the_log_of_the_sms_screen_hold_with_the_hook_on(): void
    {
        config(['studio.sms.global_hourly_cap' => 0, 'studio.sms.recipient_hourly_cap' => 1]);
        $this->hook(AuthHooks::SEND_SMS, AuthHook::TYPE_HTTP, self::WEBHOOK);
        $this->answer = fn () => Http::response(null, 204);
        $sender = app(SmsSender::class);
        $this->assertInstanceOf(HookedSmsSender::class, $sender);

        $sender->sendFor(SmsMessage::OTP, '+221700000002', 'Your code is 123456');

        // Logged like any message: the number masked, no body for a sign-in code.
        $logged = SmsMessage::query()->sole();
        $this->assertSame([HookedSmsSender::PROVIDER, SmsMessage::SENT, SmsMessage::OTP, null], [$logged->provider, $logged->status, $logged->purpose, $logged->body]);
        $this->assertNotNull($logged->sent_at);
        $this->assertStringNotContainsString('221700000002', (string) json_encode($logged->toArray()));

        // The cap of the number is reached: refused before the hook is asked.
        try {
            $sender->sendFor(SmsMessage::OTP, '+221700000002', 'Your code is 654321');
            $this->fail('The cap is 1.');
        } catch (SmsRateLimited) {
            // Expected.
        }
        Http::assertSentCount(1);
        $this->assertSame('rate_limited', SmsMessage::query()->where('status', SmsMessage::FAILED)->sole()->error);

        // The global cap too, whatever the number.
        config(['studio.sms.global_hourly_cap' => 1, 'studio.sms.recipient_hourly_cap' => 0]);
        Cache::flush();
        app(AuthHooks::class)->forgetCache();
        $sender->send('+221700000003', 'Hello');
        try {
            $sender->send('+221700000004', 'Hello again');
            $this->fail('The global cap is 1.');
        } catch (SmsRateLimited) {
            // Expected.
        }
        Http::assertSentCount(2);
        $this->assertSame(4, SmsMessage::query()->count());
    }

    public function test_send_sms_as_a_postgres_function(): void
    {
        DB::unprepared(<<<'SQL'
            create table public.hook_outbox (phone text, body text);
            create function public.hook_sms(event jsonb) returns jsonb language sql security definer as $$
                insert into public.hook_outbox values (event -> 'sms' ->> 'phone', event -> 'sms' ->> 'message') returning '{}'::jsonb
            $$;
            SQL);
        $this->hook(AuthHooks::SEND_SMS, AuthHook::TYPE_POSTGRES, 'public.hook_sms');

        app(SmsSender::class)->send('+221700000001', 'Hello');

        $this->assertSame(['+221700000001'], DB::table('hook_outbox')->pluck('phone')->all());
        $this->assertSame([HookedSmsSender::PROVIDER], SmsMessage::query()->where('status', SmsMessage::SENT)->pluck('provider')->all());
    }

    public function test_send_email_replaces_the_mailer(): void
    {
        $this->hook(AuthHooks::SEND_EMAIL, AuthHook::TYPE_HTTP, self::WEBHOOK);
        $this->answer = fn () => Http::response([]);
        $sent = fn (): int => count(app('mailer')->getSymfonyTransport()->messages());

        Mail::raw('Your link: https://app.example.test/verify', fn ($message) => $message->to('ada@example.test')->subject('Confirm your address'));

        Http::assertSent(fn (Request $request): bool => $request['email']['to'] === ['ada@example.test']
            && $request['email']['subject'] === 'Confirm your address'
            && str_contains((string) $request['email']['text'], 'https://app.example.test/verify'));
        $this->assertSame(0, $sent());

        // Failing and configured to let through: the mailer sends as usual.
        $this->hook(AuthHooks::SEND_EMAIL, AuthHook::TYPE_HTTP, self::WEBHOOK, AuthHook::ALLOW);
        $this->answer = fn () => Http::response('no', 500);
        Mail::raw('Hello', fn ($message) => $message->to('ada@example.test')->subject('Hi'));
        $this->assertSame(1, $sent());
    }

    public function test_send_email_as_a_postgres_function(): void
    {
        DB::unprepared(<<<'SQL'
            create table public.hook_mails (recipient text, subject text);
            create function public.hook_mail(event jsonb) returns jsonb language sql security definer as $$
                insert into public.hook_mails values (event -> 'email' -> 'to' ->> 0, event -> 'email' ->> 'subject') returning '{}'::jsonb
            $$;
            SQL);
        $this->hook(AuthHooks::SEND_EMAIL, AuthHook::TYPE_POSTGRES, 'public.hook_mail');

        Mail::raw('Hello', fn ($message) => $message->to('ada@example.test')->subject('Hi'));

        $this->assertSame(['Hi'], DB::table('hook_mails')->pluck('subject')->all());
        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());
    }

    // ---- Addresses a webhook may not have -----------------------------------

    public function test_a_webhook_is_never_sent_to_an_internal_address(): void
    {
        $user = $this->makeUser();

        $targets = [
            'http://hooks.example.test/auth' => null,                   // not https
            'https://169.254.169.254/latest/meta-data' => null,         // cloud metadata
            'https://127.0.0.1/hook' => null,                           // loopback
            'https://user:pw@hooks.example.test/auth' => null,          // credentials
            'https://intranet.example.test/hook' => '10.0.0.5',         // a public name on a private address
            'https://rebind.example.test/hook' => '169.254.169.254',
        ];

        foreach ($targets as $target => $address) {
            $this->resolved = $address ?? '93.184.216.34';
            $this->hook(AuthHooks::CUSTOM_ACCESS_TOKEN, AuthHook::TYPE_HTTP, $target);

            $result = app(AuthHooks::class)->test(AuthHooks::CUSTOM_ACCESS_TOKEN);
            $this->assertSame('unsafe_url', $result['reason'], $target);

            // Fails closed: no token, and nothing left the server.
            $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => self::PASSWORD])->assertStatus(503);
        }

        Http::assertNothingSent();
    }

    // ---- Studio -------------------------------------------------------------

    public function test_an_administrator_configures_a_webhook_and_sees_its_secret_once(): void
    {
        $this->answer = fn () => Http::response(['claims' => ['plan' => 'gold']]);
        $admin = $this->makeUser('admin');
        $device = $this->browserLogin($admin);

        $list = $this->send($device, 'GET', '/api/studio/auth-hooks')->assertOk();
        $this->assertSame(array_keys(AuthHooks::HOOKS), array_column($list->json('data.hooks'), 'hook'));
        $this->assertSame(['deny', 'deny', 'allow', 'deny', 'deny'], array_column($list->json('data.hooks'), 'failure_mode'));
        $this->assertSame([false, false, false, false, false], array_column($list->json('data.hooks'), 'enabled'));

        $body = ['enabled' => true, 'type' => 'http', 'target' => self::WEBHOOK, 'failure_mode' => 'deny', 'timeout_ms' => 1500];
        $saved = $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', $body)->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.secret_configured', true);
        $secret = (string) $saved->json('data.secret');
        $this->assertStringStartsWith(HttpHookRunner::SECRET_PREFIX, $secret);

        // In the vault, not in the table; never listed again; not sent again on a save of the same address.
        $this->assertSame($secret, app(Vault::class)->get(AuthHooks::secretName('custom_access_token')));
        $this->assertStringNotContainsString($secret, (string) json_encode(DB::table('auth_hooks')->get()));
        $this->assertStringNotContainsString($secret, (string) $this->send($device, 'GET', '/api/studio/auth-hooks')->getContent());
        $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', ['timeout_ms' => 2000] + $body)->assertOk()->assertJsonMissingPath('data.secret');

        // The hook is live.
        $this->assertSame('gold', $this->claims($this->tokenLogin($this->makeUser())['token'])['plan']);

        // The test button sends a sample event and shows the answer.
        $this->send($device, 'POST', '/api/studio/auth-hooks/custom_access_token/test')->assertOk()
            ->assertJsonPath('data.ok', true)->assertJsonPath('data.response.claims.plan', 'gold')->assertJsonPath('data.event.metadata.test', true);

        // A new secret on request, and for a new address.
        $rotated = (string) $this->send($device, 'POST', '/api/studio/auth-hooks/custom_access_token/secret')->assertOk()->json('data.secret');
        $this->assertNotSame($secret, $rotated);
        $moved = (string) $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', ['target' => 'https://other.example.test/auth'] + $body)->assertOk()->json('data.secret');
        $this->assertNotSame($rotated, $moved);
        $this->assertNotSame('', $moved);

        // Logged, without any of the secrets.
        $events = Activity::query()->where('log_name', 'security')->where('description', 'studio auth hooks')->get();
        $this->assertEqualsCanonicalizing(['auth_hook.updated', 'auth_hook.secret_rotated', 'auth_hook.tested'], $events->pluck('event')->unique()->values()->all());
        foreach ($events as $activity) {
            foreach ([$secret, $rotated, $moved] as $value) {
                $this->assertStringNotContainsString($value, (string) json_encode($activity->properties));
            }
        }
    }

    public function test_the_studio_refuses_what_cannot_be_called(): void
    {
        $admin = $this->makeUser('admin');
        $device = $this->browserLogin($admin);
        $body = ['enabled' => true, 'type' => 'http', 'failure_mode' => 'deny', 'timeout_ms' => 1500];

        // Nothing to sign for a hook that is not a webhook.
        $this->send($device, 'POST', '/api/studio/auth-hooks/custom_access_token/secret')->assertStatus(422);
        $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', ['target' => 'http://hooks.example.test/x'] + $body)->assertStatus(422);
        $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', ['target' => 'https://169.254.169.254/x'] + $body)->assertStatus(422);
        $this->resolved = '192.168.1.10';
        $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', ['target' => 'https://intranet.example.test/x'] + $body)->assertStatus(422);
        $this->resolved = '93.184.216.34';
        $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', ['target' => ''] + $body)->assertStatus(422);
        $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', ['timeout_ms' => 60000, 'target' => self::WEBHOOK] + $body)->assertStatus(422);
        $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', ['failure_mode' => 'maybe', 'target' => self::WEBHOOK] + $body)->assertStatus(422);
        $this->send($device, 'PUT', '/api/studio/auth-hooks/unknown_hook', ['target' => self::WEBHOOK] + $body)->assertStatus(404);

        $function = ['type' => 'postgres'] + $body;
        $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', ['target' => 'public.missing_function'] + $function)->assertStatus(422);
        $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', ['target' => 'pg_catalog.pg_sleep'] + $function)->assertStatus(422);
        $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', ['target' => 'public.f(); drop table users; --'] + $function)->assertStatus(422);

        $this->assertSame(0, AuthHook::query()->count());

        // The rate limit of the screen counts per account and minute.
        $this->travel(61)->seconds();
        DB::unprepared("create function public.hook_ok(event jsonb) returns jsonb language sql as \$\$ select jsonb_build_object('claims', jsonb_build_object('ok', true)) \$\$;");
        $this->send($device, 'PUT', '/api/studio/auth-hooks/custom_access_token', ['target' => 'public.hook_ok'] + $function)->assertOk()->assertJsonMissingPath('data.secret');
        $this->send($device, 'POST', '/api/studio/auth-hooks/custom_access_token/test')->assertOk()->assertJsonPath('data.ok', true)->assertJsonPath('data.response.claims.ok', true);
    }

    public function test_only_an_administrator_in_a_fresh_interactive_session_reaches_the_screen(): void
    {
        $member = $this->browserLogin($this->makeUser());
        $this->send($member, 'GET', '/api/studio/auth-hooks')->assertStatus(403);
        $this->send($member, 'PUT', '/api/studio/auth-hooks/post_login', [])->assertStatus(403);

        // Never with a token, whatever its scopes.
        $admin = $this->makeUser('admin');
        $token = ['token' => app(AccessTokens::class)->create($admin, 'all', AccessTokenScopes::ALL, now()->addDay())['plain']];
        $this->send($token, 'GET', '/api/studio/auth-hooks')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->send($token, 'POST', '/api/studio/auth-hooks/post_login/test')->assertStatus(403);

        // A write needs a recent authentication.
        $device = $this->browserLogin($admin);
        $this->travel(10)->minutes();
        $this->send($device, 'PUT', '/api/studio/auth-hooks/post_login', ['enabled' => false, 'type' => 'http', 'failure_mode' => 'allow', 'timeout_ms' => 1000])
            ->assertStatus(403)->assertJsonPath('reauthentication_required', true);
    }

    // ---- Helpers ------------------------------------------------------------

    /**
     * Stores the configuration of a hook; for a webhook, returns its signing secret.
     */
    private function hook(string $hook, string $type, string $target, string $failureMode = AuthHook::DENY, int $timeoutMs = 2000): string
    {
        AuthHook::query()->updateOrCreate(['hook' => $hook], [
            'enabled' => true, 'type' => $type, 'target' => $target, 'failure_mode' => $failureMode, 'timeout_ms' => $timeoutMs,
        ]);
        app(AuthHooks::class)->forgetCache();

        if ($type !== AuthHook::TYPE_HTTP) {
            return '';
        }

        $secret = HttpHookRunner::generateSecret();
        app(Vault::class)->put(AuthHooks::secretName($hook), $secret);

        return $secret;
    }

    /**
     * @return array<string, mixed>
     */
    private function claims(string $token): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
    }

    /**
     * @return array<string, string>
     */
    private function registration(string $email): array
    {
        return ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => $email, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
    }
}
