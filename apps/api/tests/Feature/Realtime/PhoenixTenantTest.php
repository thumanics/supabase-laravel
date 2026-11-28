<?php

declare(strict_types=1);

namespace Tests\Feature\Realtime;

use App\Services\Chat\PhoenixRealtime;
use App\Services\Chat\PhoenixTenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SupabaseLaravel\Auth\Services\KeyManager;
use Tests\Feature\Auth\AuthTestCase;

/**
 * A stock @supabase/supabase-js client on the Supabase Realtime (Phoenix)
 * server: the tenant of the installation is given the JWKS of the API (so it
 * verifies the ES256 access tokens) next to its HS256 secret, and an anon
 * key (a JWT of the tenant) stands for the opaque project key in the address
 * of the socket. The server itself is faked: what is checked is what is sent
 * to it and what each token is signed with.
 */
class PhoenixTenantTest extends AuthTestCase
{
    private const SECRET = 'a-shared-secret-of-at-least-32-characters';

    private const ADMIN_SECRET = 'the-api-jwt-secret-of-the-server-32-chars';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'chat.phoenix.enabled' => true,
            'chat.phoenix.url' => 'http://phoenix.test:4000',
            'chat.phoenix.host' => 'realtime-dev.test',
            'chat.phoenix.ws_url' => 'ws://realtime-dev.test:4000/socket',
            'chat.phoenix.jwt_secret' => self::SECRET,
            'chat.phoenix.admin_secret' => self::ADMIN_SECRET,
        ]);
    }

    public function test_the_tenant_is_the_first_label_of_the_host_unless_configured(): void
    {
        $phoenix = app(PhoenixRealtime::class);
        $this->assertSame('realtime-dev', $phoenix->tenantName());

        config(['chat.phoenix.host' => '']);
        $this->assertSame('phoenix', $phoenix->tenantName(), 'the host of the address');

        config(['chat.phoenix.url' => 'http://10.0.0.4:4000']);
        $this->assertSame('', $phoenix->tenantName(), 'an address names no tenant');

        config(['chat.phoenix.tenant' => 'Realtime-Dev']);
        $this->assertSame('realtime-dev', $phoenix->tenantName());

        config(['chat.phoenix.tenant' => 'not a label']);
        $this->assertSame('', $phoenix->tenantName());
    }

    public function test_the_anon_key_is_a_stable_anon_jwt_of_the_tenant(): void
    {
        $key = app(PhoenixRealtime::class)->anonKey();

        $this->assertTrue(self::signedWith($key, self::SECRET));
        $this->assertSame(['alg' => 'HS256', 'typ' => 'JWT'], self::part($key, 0));
        $claims = self::part($key, 1);
        $this->assertSame('anon', $claims['role']);
        $this->assertSame(PhoenixRealtime::ANON_KEY_EXPIRES_AT, $claims['exp']);
        $this->assertGreaterThan(now()->getTimestamp(), $claims['exp']);
        $this->assertArrayNotHasKey('sub', $claims);

        $this->travel(3)->days();
        $this->assertSame($key, app(PhoenixRealtime::class)->anonKey(), 'the same key at every call');

        $this->assertSame(0, Artisan::call('realtime:phoenix-tenant', ['--anon-key' => true]));
        $this->assertSame($key, trim(Artisan::output()));
    }

    public function test_the_jwks_of_the_api_is_pushed_to_the_tenant(): void
    {
        Http::fake(['*' => Http::response(['data' => ['external_id' => 'realtime-dev']], 200)]);
        $published = array_column(app(KeyManager::class)->jwks()['keys'], 'kid');
        $this->assertNotEmpty($published);

        $this->assertSame(0, Artisan::call('realtime:phoenix-tenant'));

        $requests = array_map(static fn (array $pair): Request => $pair[0], Http::recorded()->all());
        $this->assertSame(['GET', 'PUT'], array_map(static fn (Request $request): string => $request->method(), $requests));

        foreach ($requests as $request) {
            $this->assertSame('http://phoenix.test:4000/api/tenants/realtime-dev', $request->url());
            $token = substr($request->header('Authorization')[0] ?? '', 7);
            $this->assertTrue(self::signedWith($token, self::ADMIN_SECRET), 'the administration API takes the secret of the server');
            $this->assertFalse(self::signedWith($token, self::SECRET));
        }

        $tenant = $requests[1]->data()['tenant'];
        $this->assertSame(['jwt_jwks'], array_keys($tenant), 'never the secret: the server would take it as a change and disconnect every socket');
        $this->assertSame($published, array_column($tenant['jwt_jwks']['keys'], 'kid'));

        foreach ($tenant['jwt_jwks']['keys'] as $key) {
            $this->assertSame(['alg', 'crv', 'kid', 'kty', 'use', 'x', 'y'], self::sortedKeys($key), 'public members only');
            $this->assertSame('ES256', $key['alg']);
        }

        $this->assertSame(0, Artisan::call('realtime:phoenix-tenant', ['--jwks' => true]));
        $this->assertSame($tenant['jwt_jwks'], json_decode(trim(Artisan::output()), true));
    }

    public function test_a_tenant_missing_on_the_server_is_never_created_half_way(): void
    {
        Http::fake(['*' => Http::response(['error' => 'not found'], 404)]);

        $this->assertSame(1, Artisan::call('realtime:phoenix-tenant'));
        $this->assertStringContainsString('does not exist on the realtime server', Artisan::output());
        Http::assertSentCount(1);
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PUT');
    }

    public function test_a_refusal_of_the_server_fails_the_command(): void
    {
        Http::fake(['*' => Http::response('', 403)]);
        $this->assertSame(1, Artisan::call('realtime:phoenix-tenant'));
        $this->assertStringContainsString('CHAT_PHOENIX_ADMIN_SECRET', Artisan::output());

        config(['chat.phoenix.url' => '']);
        $this->assertSame(1, Artisan::call('realtime:phoenix-tenant'));
    }

    public function test_without_a_table_of_messages_no_policy_is_written(): void
    {
        $this->assertFalse(app(PhoenixTenant::class)->applyPolicies());
        $this->assertSame(0, Artisan::call('realtime:phoenix-tenant', ['--policies' => true]));
        $this->assertStringContainsString('No realtime.messages table yet', Artisan::output());
    }

    public function test_once_the_server_created_its_table_the_policies_of_the_application_are_written(): void
    {
        // What the server creates on its first start, reduced to what the policies read.
        DB::unprepared(<<<'SQL'
            create schema if not exists realtime;
            create table realtime.messages (id bigserial primary key, topic text not null, extension text not null);
            alter table realtime.messages enable row level security;
            create function realtime.topic() returns text language sql stable as $$ select current_setting('realtime.topic', true) $$;
            SQL);

        $this->assertSame(0, Artisan::call('realtime:phoenix-tenant', ['--policies' => true]));
        $this->assertStringContainsString('re-created', Artisan::output());
        $this->assertTrue(app(PhoenixTenant::class)->applyPolicies(), 'again: nothing changes');

        $policies = DB::table('pg_policies')->where('schemaname', 'realtime')->where('tablename', 'messages')->orderBy('policyname')->pluck('policyname')->all();
        $this->assertSame(['chat_rooms_members_read', 'realtime_topics_granted_read', 'realtime_topics_granted_write'], $policies);
    }

    public function test_the_anon_key_as_the_key_of_a_stock_client_is_ignored_by_the_api(): void
    {
        $anon = app(PhoenixRealtime::class)->anonKey();
        $user = $this->makeUser();

        // Signed out, supabase-js sends its key as `apikey` and as the bearer.
        $this->getJson('/auth/v1/settings', ['apikey' => $anon, 'Authorization' => 'Bearer '.$anon])->assertOk();
        $this->getJson('/auth/v1/user', ['apikey' => $anon, 'Authorization' => 'Bearer '.$anon])->assertUnauthorized();

        // Signed in, the bearer is the access token of the account: the anon key changes nothing.
        $session = $this->tokenLogin($user);
        $this->app['auth']->forgetGuards();
        $this->getJson('/auth/v1/user', ['apikey' => $anon, 'Authorization' => 'Bearer '.$session['token']])
            ->assertOk()->assertJsonPath('email', $user->email);

        // That access token is what the tenant verifies with the pushed JWKS: ES256, a key id, role and exp.
        $header = self::part($session['token'], 0);
        $claims = self::part($session['token'], 1);
        $this->assertSame(['ES256', 'JWT'], [$header['alg'], $header['typ']]);
        $this->assertContains($header['kid'], array_column(app(PhoenixTenant::class)->jwks()['keys'], 'kid'));
        $this->assertSame('authenticated', $claims['role']);
        $this->assertIsInt($claims['exp']);
    }

    public function test_an_administrator_reads_the_anon_key_in_the_studio(): void
    {
        $device = $this->browserLogin($this->makeUser('admin'));

        $this->send($device, 'GET', '/api/studio/realtime-key')->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.tenant', 'realtime-dev')
            ->assertJsonPath('data.anon_key', app(PhoenixRealtime::class)->anonKey())
            ->assertJsonPath('data.websocket_url', preg_replace('/^http/', 'ws', rtrim((string) config('app.url'), '/')).'/realtime/v1/websocket');

        config(['chat.phoenix.jwt_secret' => '']);
        $this->send($device, 'GET', '/api/studio/realtime-key')->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.anon_key', null);

        $user = $this->browserLogin($this->makeUser());
        $this->send($user, 'GET', '/api/studio/realtime-key')->assertForbidden();
    }

    private static function signedWith(string $token, string $secret): bool
    {
        [$header, $payload, $signature] = explode('.', $token);

        return hash_equals(rtrim(strtr(base64_encode(hash_hmac('sha256', $header.'.'.$payload, $secret, true)), '+/', '-_'), '='), $signature);
    }

    /** @return array<string, mixed> */
    private static function part(string $token, int $index): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', $token)[$index], '-_', '+/')), true);
    }

    /**
     * @param  array<string, mixed>  $key
     * @return list<string>
     */
    private static function sortedKeys(array $key): array
    {
        $names = array_keys($key);
        sort($names);

        return $names;
    }
}
