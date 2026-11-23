<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Http\Middleware\CacheResponse;
use App\Models\ThirdPartyIssuer;
use App\Models\User;
use App\Services\ThirdPartyAuth\ThirdPartyClaims;
use App\Services\ThirdPartyAuth\ThirdPartyTokens;
use App\Services\ThirdPartyAuth\ThirdPartyUser;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Orion\Http\Requests\Request as OrionRequest;
use Orion\Http\Resources\Resource as OrionResource;
use SupabaseLaravel\Auth\Services\KeyManager;
use SupabaseLaravel\Rls\Facades\Rls;
use Tests\Feature\Auth\Support\ThirdPartyNote;
use Tests\Feature\Auth\Support\ThirdPartyNotePolicy;
use Tests\Feature\Rest\PermissiveUserPolicy;
use Tests\Feature\Rest\RestTestCase;

/**
 * Third-party authentication: a token signed by an issuer an administrator
 * trusts opens the Data API and the storage under the row policies, with
 * its claims, and nothing else. The issuer is a fake one: its JWKS is served
 * by Http::fake and its tokens are signed here with keys made for the tests.
 *
 * `tp_notes` is served with an Orion policy that allows everything, and
 * `directory` serves the users table the same way: only the row policies of
 * PostgreSQL stand between a caller and a row.
 */
class ThirdPartyAuthTest extends RestTestCase
{
    private const ISSUER = 'https://securetoken.example.com/project-1';

    private const JWKS = 'https://keys.example.com/jwks.json';

    private const AUDIENCE = 'project-1';

    /** @var array{pem: string, public: string, jwk: array<string, string>}|null */
    private static ?array $rsa = null;

    /** @var array{pem: string, public: string, jwk: array<string, string>}|null */
    private static ?array $rogue = null;

    /** @var array{pem: string, public: string, jwk: array<string, string>}|null */
    private static ?array $ec = null;

    private ThirdPartyIssuer $issuer;

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';

        $app->booting(function () use ($app): void {
            $open = ['request' => OrionRequest::class, 'resource' => OrionResource::class];

            $app['config']->set('rest.resources.tp_notes', $open + [
                'model' => ThirdPartyNote::class,
                'policy' => ThirdPartyNotePolicy::class,
                'filterable' => ['id', 'owner', 'org', 'body'],
                'sortable' => ['id'],
            ]);
            $app['config']->set('rest.resources.directory', $open + [
                'model' => User::class,
                'policy' => PermissiveUserPolicy::class,
                'filterable' => ['id', 'email'],
                'sortable' => ['id'],
            ]);
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        self::$rsa ??= self::rsaKey('rsa-1');
        self::$rogue ??= self::rsaKey('rsa-1');
        self::$ec ??= self::ecKey('ec-1');

        // No DNS from the tests: the names below do not exist.
        config(['supabase-auth.sso.url.allow_private' => false, 'supabase-auth.sso.url.resolve_dns' => false]);

        Http::fake([self::JWKS => Http::response(['keys' => [self::$rsa['jwk'], self::$ec['jwk']]])]);

        DB::statement('create table tp_notes (id bigserial primary key, owner text not null, org text, body text not null)');
        Rls::enable('tp_notes');
        Rls::expose('tp_notes');
        DB::statement('grant usage, select on sequence tp_notes_id_seq to authenticated');
        Rls::policy('tp_notes', 'tp_notes_owner')->for('all')->to('authenticated')->usingAndCheck("owner = (auth.jwt() ->> 'sub')")->create();
        Rls::policy('tp_notes', 'tp_notes_org')->for('select')->to('authenticated')->using("org is not null and org = (auth.jwt() ->> 'org_id')")->create();

        $this->issuer = ThirdPartyIssuer::query()->create([
            'name' => 'Firebase',
            'issuer' => self::ISSUER,
            'jwks_url' => self::JWKS,
            'audiences' => [self::AUDIENCE],
            'claims' => ['sub' => 'sub', 'email' => 'email', 'role' => null],
            'allowed_roles' => [],
            'tables' => ['tp_notes', 'directory'],
            'storage' => true,
            'enabled' => true,
        ]);
    }

    public function test_a_token_of_a_trusted_issuer_reads_and_writes_the_data_api_under_the_row_policies(): void
    {
        $me = $this->issuer->id.':firebase-uid-1';
        DB::table('tp_notes')->insert([
            ['owner' => $me, 'org' => null, 'body' => 'mine'],
            ['owner' => 'somebody-else', 'org' => 'acme', 'body' => 'of my organisation'],
            ['owner' => 'somebody-else', 'org' => 'other', 'body' => 'hidden'],
            // A subject of the issuer is never matched without its issuer.
            ['owner' => 'firebase-uid-1', 'org' => null, 'body' => 'not namespaced'],
        ]);
        $token = $this->token(['sub' => 'firebase-uid-1', 'org_id' => 'acme', 'email' => 'Ada@Example.Test']);

        // The policies see the claims of the token, like auth.jwt() on Supabase.
        $this->assertSame(['mine', 'of my organisation'], $this->column($this->as($token, 'GET', 'tp_notes?select=body&order=id')->assertOk(), 'body'));

        $this->as($token, 'POST', 'tp_notes', ['owner' => $me, 'body' => 'written with a third-party token'])->assertCreated();
        $this->as($token, 'POST', 'tp_notes', ['owner' => 'somebody-else', 'body' => 'forged'])->assertStatus(403)->assertJsonPath('code', '42501');
        $this->as($token, 'PATCH', 'tp_notes?body=eq.hidden', ['body' => 'changed'], ['Prefer' => 'return=representation'])->assertOk()->assertExactJson([]);
        $this->assertSame(['hidden', 'mine', 'not namespaced', 'of my organisation', 'written with a third-party token'], DB::table('tp_notes')->orderBy('body')->pluck('body')->all());

        // ES256 is the other accepted algorithm.
        $this->assertSame(['mine', 'written with a third-party token'], $this->column(
            $this->as($this->token(['sub' => 'firebase-uid-1'], self::$ec, 'ES256'), 'GET', 'tp_notes?select=body&order=id')->assertOk(),
            'body',
        ));

        // Without a token the table stays closed.
        $this->app['auth']->forgetGuards();
        $this->rest('GET', 'tp_notes?select=body')->assertStatus(401);
    }

    public function test_a_third_party_token_is_never_an_account_nor_an_administrator(): void
    {
        $admin = $this->makeUser('admin');
        $member = $this->makeUser('user');

        // Everything a token could say to pass for the administrator.
        $token = $this->token([
            'sub' => (string) $admin->id,
            'email' => $admin->email,
            'role' => 'service_role',
            'aal' => 'aal2',
            'session_id' => 'forged',
            'app_metadata' => ['roles' => ['admin'], 'permissions' => ['users.view']],
            'user_metadata' => ['roles' => ['admin']],
            'roles' => ['admin'],
        ]);

        // The users table lists everybody to an administrator, their own row
        // to an account: this caller is neither.
        $this->as($token, 'GET', 'directory?select=id')->assertOk()->assertExactJson([]);
        $this->as($token, 'PATCH', "directory?id=eq.{$member->id}", ['first_name' => 'Forged'], ['Prefer' => 'return=representation'])->assertOk()->assertExactJson([]);
        $this->as($token, 'GET', 'admin/tables')->assertStatus(401);
        $this->assertNotSame('Forged', $member->refresh()->first_name);

        $user = app(ThirdPartyTokens::class)->resolve($token);
        $this->assertInstanceOf(ThirdPartyUser::class, $user);
        $this->assertFalse($user->exists);
        $this->assertNull($user->getKey());
        $this->assertSame($this->issuer->id.':'.$admin->id, $user->getAuthIdentifier());
        $this->assertFalse($user->hasRole('admin'));
        $this->assertFalse($user->hasAnyRole(['admin', 'user']));
        $this->assertFalse($user->hasPermissionTo('users.view'));

        // What PostgreSQL receives: the role, the subject and app_metadata are
        // set by the server, the rest of the token is passed on.
        $claims = Rls::claimsForUser($user);
        $this->assertSame('authenticated', $claims['role']);
        $this->assertSame($this->issuer->id.':'.$admin->id, $claims['sub']);
        $this->assertSame('aal1', $claims['aal']);
        $this->assertArrayNotHasKey('session_id', $claims);
        $this->assertSame([], $claims['app_metadata']['roles']);
        $this->assertSame([], $claims['app_metadata']['permissions']);
        $this->assertSame('third_party', $claims['app_metadata']['provider']);
        $this->assertSame([], $claims['user_metadata']);
        $this->assertSame(['admin'], $claims['roles']);
        $this->assertSame((string) $admin->id, $claims['third_party']['sub']);
        $this->assertSame('service_role', $claims['third_party']['claims']['role']);

        // An issuer may be allowed to give application roles: only those, never an administrator one.
        $this->issuer->update(['claims' => ['role' => 'roles'] + $this->issuer->claims, 'allowed_roles' => ['editor', 'admin']]);
        $user = app(ThirdPartyTokens::class)->resolve($this->token(['sub' => 'u2', 'roles' => ['editor', 'admin', 'owner']]));
        $this->assertInstanceOf(ThirdPartyUser::class, $user);
        $this->assertSame(['editor'], Rls::claimsForUser($user)['app_metadata']['roles']);
        $this->assertSame(['editor'], app(ThirdPartyClaims::class)([], $user, null)['app_metadata']['roles']);
        $this->as($this->token(['sub' => 'u2', 'roles' => ['admin']]), 'GET', 'directory?select=id')->assertOk()->assertExactJson([]);
    }

    public function test_tokens_that_are_not_asymmetrically_signed_by_the_issuer_are_refused(): void
    {
        $claims = ['sub' => 'firebase-uid-1'] + $this->defaults();
        $segment = fn (array $data): string => KeyManager::base64url((string) json_encode($data));

        // `alg: none`, and the HS family (with the public key of the issuer as
        // the shared secret, the classic confusion): refused before any key is fetched.
        $none = $segment(['alg' => 'none', 'typ' => 'JWT', 'kid' => 'rsa-1']).'.'.$segment($claims).'.';
        $this->as($none, 'GET', 'tp_notes?select=body')->assertStatus(401);
        $this->as(JWT::encode($claims, self::$rsa['public'], 'HS256', 'rsa-1'), 'GET', 'tp_notes?select=body')->assertStatus(401);
        $this->as(JWT::encode($claims, str_repeat('s', 64), 'HS512', 'rsa-1'), 'GET', 'tp_notes?select=body')->assertStatus(401);
        Http::assertNothingSent();

        $refused = [
            'signed by another key under the same key id' => $this->token([], self::$rogue),
            'an unknown issuer' => $this->token(['iss' => 'https://evil.example.com']),
            'another audience' => $this->token(['aud' => 'project-2']),
            'expired' => $this->token(['exp' => time() - 3600, 'iat' => time() - 7200]),
            'no expiry' => $this->token(['exp' => null]),
            'not valid yet' => $this->token(['nbf' => time() + 3600]),
            'no subject' => $this->token(['sub' => null]),
            'a key address of its own' => JWT::encode(['sub' => 'x'] + $this->defaults(), self::$rogue['pem'], 'RS256', 'rsa-1', ['jku' => 'https://evil.example.com/jwks.json', 'jwk' => self::$rogue['jwk']]),
            'an algorithm that is not the one of the key' => JWT::encode(['sub' => 'x'] + $this->defaults(), self::$ec['pem'], 'ES256', 'rsa-1'),
        ];

        foreach ($refused as $why => $token) {
            $this->as($token, 'GET', 'tp_notes?select=body')->assertStatus(401, $why);
        }
        Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), 'evil.example.com'));

        // A token of this application is not a third-party one, even from an issuer row naming it.
        $this->issuer->update(['issuer' => (string) config('supabase-auth.jwt.issuer')]);
        $this->as($this->token(['iss' => (string) config('supabase-auth.jwt.issuer')]), 'GET', 'tp_notes?select=body')->assertStatus(401);

        // A disabled issuer is trusted no more.
        $this->issuer->update(['issuer' => self::ISSUER, 'enabled' => false]);
        $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertStatus(401);
        $this->issuer->update(['enabled' => true]);
        $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertOk();
    }

    public function test_a_third_party_token_only_opens_the_data_api_and_the_storage(): void
    {
        $token = $this->token(['sub' => 'firebase-uid-1']);
        $headers = ['Authorization' => 'Bearer '.$token];

        foreach (['/auth/v1/user', '/auth/v1/sessions', '/api/users', '/api/user-menus', '/api/studio/vault', '/api/studio/identity-providers/issuers', '/api/access-tokens'] as $uri) {
            $this->app['auth']->forgetGuards();
            $this->getJson($uri, $headers)->assertStatus(401);
        }

        // The storage takes it as a signed-in caller (role `authenticated`):
        // what it sees there is what the bucket rules give to that role.
        $this->app['auth']->forgetGuards();
        $this->getJson('/storage/v1/bucket')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->getJson('/storage/v1/bucket', $headers)->assertOk();

        // On the Data API itself, an issuer only reaches the tables it was
        // opened to: not the reference tables every account reads, not through
        // an embedded relation, not the RPC functions, the document or the
        // administration endpoints.
        foreach (['roles', 'permissions', 'menus', 'categories', 'users', 'directory?select=id,roles(name)', 'admin/tables'] as $path) {
            $this->as($token, 'GET', $path)->assertStatus(401, $path);
        }
        $this->as($token, 'POST', 'rpc/match_tp_notes', ['query_text' => 'x'])->assertStatus(401);
        $this->as($token, 'GET', 'tp_notes?select=body')->assertOk();

        // Nothing is opened by default, and the storage is opened apart.
        $this->issuer->update(['tables' => [], 'storage' => false]);
        $this->as($token, 'GET', 'tp_notes?select=body')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->getJson('/storage/v1/bucket', $headers)->assertStatus(401);
        $this->issuer->update(['tables' => ['tp_notes'], 'storage' => true]);

        // Switched off, it opens nothing.
        config(['third-party-auth.enabled' => false]);
        $this->as($token, 'GET', 'tp_notes?select=body')->assertStatus(401);
    }

    public function test_an_unknown_key_id_refreshes_the_jwks_at_most_once_per_window(): void
    {
        $fetched = fn (): int => Http::recorded(fn (HttpRequest $request): bool => $request->url() === self::JWKS)->count();

        $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertOk();
        $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertOk();
        $this->assertSame(1, $fetched(), 'the keys are cached');

        foreach (['ghost-1', 'ghost-2', 'ghost-3'] as $kid) {
            $this->as(JWT::encode(['sub' => 'x'] + $this->defaults(), self::$rogue['pem'], 'RS256', $kid), 'GET', 'tp_notes?select=body')->assertStatus(401);
        }
        $this->assertSame(2, $fetched(), 'one fresh copy for the unknown key ids of a window');

        $this->travel(2)->minutes();
        $this->as(JWT::encode(['sub' => 'x', 'iat' => time(), 'exp' => time() + 300] + $this->defaults(), self::$rogue['pem'], 'RS256', 'ghost-4'), 'GET', 'tp_notes?select=body')->assertStatus(401);
        $this->assertSame(3, $fetched());
    }

    public function test_a_jwks_that_is_down_is_asked_once_per_window_whatever_the_number_of_requests(): void
    {
        $down = 'https://down.example.com/jwks.json';
        Http::fake([$down => Http::response('down', 503)]);
        $this->issuer->update(['jwks_url' => $down]);

        // Nothing is cached and the issuer does not answer: one call, not one per request.
        for ($request = 0; $request < 5; $request++) {
            $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertStatus(401);
        }
        Http::assertSentCount(1);

        // The next window tries again, once.
        $this->travel(2)->minutes();
        $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertStatus(401);
        $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertStatus(401);
        Http::assertSentCount(2);
    }

    public function test_the_last_valid_jwks_is_kept_when_its_refresh_fails_and_a_huge_one_is_refused(): void
    {
        $rotating = 'https://rotating.example.com/jwks.json';
        $huge = 'https://huge.example.com/jwks.json';
        Http::fake([
            $rotating => Http::sequence()->push(['keys' => [self::$rsa['jwk']]])->pushStatus(503)->pushStatus(503),
            $huge => Http::response(['keys' => [self::$rsa['jwk']], 'padding' => str_repeat('a', 300_000)]),
        ]);
        $this->issuer->update(['jwks_url' => $rotating]);

        $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertOk();

        // Past the life of the cached set, the issuer is down: the keys it
        // had still open the API, and it is asked once per window.
        $this->travel(2)->hours();
        $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertOk();
        $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertOk();
        Http::assertSentCount(2);

        // But not for ever.
        $this->travel(2)->days();
        $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertStatus(401);
        Http::assertSentCount(3);

        // A set larger than the limit is refused, and nothing of it is kept.
        $this->issuer->update(['jwks_url' => $huge]);
        $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertStatus(401);
        $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertStatus(401);
        Http::assertSentCount(4);
    }

    public function test_two_third_party_subjects_never_share_a_rate_limit_or_a_cached_response(): void
    {
        config(['app.api_rate_limit' => 2, 'app.debug' => false]);
        $ada = $this->token(['sub' => 'ada']);
        $bob = $this->token(['sub' => 'bob']);

        $this->as($ada, 'GET', 'tp_notes?select=body')->assertOk();
        $this->as($ada, 'GET', 'tp_notes?select=body')->assertOk();
        $this->as($ada, 'GET', 'tp_notes?select=body')->assertStatus(429);
        // The budget of one subject is not the budget of the others.
        $this->as($bob, 'GET', 'tp_notes?select=body')->assertOk();
        $this->as($bob, 'GET', 'tp_notes?select=body')->assertOk();
        $this->as($bob, 'GET', 'tp_notes?select=body')->assertStatus(429);

        // The same for the response cache: keyed by the caller, never by a null id.
        $calls = 0;
        $serve = function (string $token) use (&$calls): string {
            $this->app['auth']->forgetGuards();
            $this->app['auth']->shouldUse('sanctum');
            $this->app['auth']->setUser(app(ThirdPartyTokens::class)->resolve($token));
            $request = Request::create('/api/cached', 'GET');
            $request->setRouteResolver(fn (): Route => new Route('GET', 'api/cached', fn (): string => ''));

            return (string) app(CacheResponse::class)->handle($request, function () use (&$calls, $token): Response {
                $calls++;

                return new Response('for '.$token);
            })->getContent();
        };

        $this->assertSame('for '.$ada, $serve($ada));
        $this->assertSame('for '.$bob, $serve($bob));
        $this->assertSame('for '.$ada, $serve($ada));
        $this->assertSame(2, $calls);
    }

    public function test_only_a_verified_address_is_published_and_the_role_is_never_the_one_of_a_token(): void
    {
        $resolve = fn (array $claims): ThirdPartyUser => app(ThirdPartyTokens::class)->resolve($this->token($claims + ['email' => 'Ada@Example.Test']))
            ?? $this->fail('The token should have been accepted.');

        foreach ([[], ['email_verified' => false], ['email_verified' => 'true'], ['email_verified' => 1]] as $unverified) {
            $user = $resolve($unverified);
            $this->assertNull($user->email);
            $this->assertNull(Rls::claimsForUser($user)['email']);
        }

        $user = $resolve(['email_verified' => true]);
        $this->assertSame('ada@example.test', $user->email);
        $this->assertSame('ada@example.test', Rls::claimsForUser($user)['email']);

        // Whatever the claims handed over say, the role is the configured one.
        $claims = app(ThirdPartyClaims::class)(['role' => 'service_role'], $resolve(['role' => 'service_role']), null);
        $this->assertSame(config('rls.roles.authenticated'), $claims['role']);
        $this->assertSame('authenticated', $claims['role']);
    }

    public function test_the_administrator_roles_of_every_module_are_forbidden_to_a_token(): void
    {
        config([
            'supabase-storage.admin_roles' => ['Storage-Boss'],
            'cron.admin_roles' => ['cron-boss'],
            'vector.admin_roles' => ['vector-boss'],
            'webhooks.admin_roles' => ['webhooks-boss'],
            'realtime.admin_roles' => ['realtime-boss'],
            'supabase-auth.admin_roles' => ['auth-boss'],
        ]);
        $bosses = ['storage-boss', 'cron-boss', 'vector-boss', 'webhooks-boss', 'realtime-boss', 'auth-boss'];

        $this->assertSame([], array_diff([...$bosses, 'admin', 'service_role'], ThirdPartyTokens::forbiddenRoles()));

        // Even when an administrator allowed them to the issuer.
        $this->issuer->update(['claims' => ['role' => 'roles'] + $this->issuer->claims, 'allowed_roles' => ['editor', 'Storage-Boss', ...$bosses]]);
        $user = app(ThirdPartyTokens::class)->resolve($this->token(['roles' => ['editor', 'Storage-Boss', ...$bosses]]));
        $this->assertInstanceOf(ThirdPartyUser::class, $user);
        $this->assertSame(['editor'], Rls::claimsForUser($user)['app_metadata']['roles']);
    }

    public function test_the_jwks_is_only_fetched_from_an_address_the_guard_accepts(): void
    {
        foreach (['https://169.254.169.254/jwks.json', 'http://keys.example.com/jwks.json', 'https://localhost/jwks.json', 'https://10.0.0.5/jwks.json'] as $url) {
            // Written past the validation of the studio.
            DB::table('auth_third_party_issuers')->where('id', $this->issuer->id)->update(['jwks_url' => $url]);
            $this->as($this->token(), 'GET', 'tp_notes?select=body')->assertStatus(401);
        }

        Http::assertNothingSent();
    }

    /**
     * A request of the Data API carrying a bearer token.
     *
     * @param  array<int|string, mixed>|null  $body
     * @param  array<string, string>  $headers
     */
    private function as(string $token, string $method, string $path, ?array $body = null, array $headers = []): TestResponse
    {
        // A guard keeps the caller it resolved: each request starts from none.
        $this->app['auth']->forgetGuards();

        return $this->rest($method, $path, $body, $headers + ['Authorization' => 'Bearer '.$token]);
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array{pem: string, public: string, jwk: array<string, string>}|null  $key
     */
    private function token(array $claims = [], ?array $key = null, string $algorithm = 'RS256'): string
    {
        $key ??= self::$rsa;
        $claims = array_filter($claims + ['sub' => 'firebase-uid-1'] + $this->defaults(), fn (mixed $value): bool => $value !== null);

        return JWT::encode($claims, (string) ($key['pem'] ?? ''), $algorithm, (string) ($key['jwk']['kid'] ?? ''));
    }

    /**
     * @return array<string, mixed>
     */
    private function defaults(): array
    {
        return ['iss' => self::ISSUER, 'aud' => self::AUDIENCE, 'iat' => time(), 'exp' => time() + 300];
    }

    /**
     * @return array{pem: string, public: string, jwk: array<string, string>}
     */
    private static function rsaKey(string $kid): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key, 'OpenSSL could not make a key (is OPENSSL_CONF set?)');
        openssl_pkey_export($key, $pem);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);

        return [
            'pem' => (string) $pem,
            'public' => (string) $details['key'],
            'jwk' => ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid, 'n' => KeyManager::base64url($details['rsa']['n']), 'e' => KeyManager::base64url($details['rsa']['e'])],
        ];
    }

    /**
     * @return array{pem: string, public: string, jwk: array<string, string>}
     */
    private static function ecKey(string $kid): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key, 'OpenSSL could not make a key (is OPENSSL_CONF set?)');
        openssl_pkey_export($key, $pem);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);

        return [
            'pem' => (string) $pem,
            'public' => (string) $details['key'],
            'jwk' => [
                'kty' => 'EC', 'use' => 'sig', 'alg' => 'ES256', 'crv' => 'P-256', 'kid' => $kid,
                'x' => KeyManager::base64url(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)),
                'y' => KeyManager::base64url(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)),
            ],
        ];
    }
}
