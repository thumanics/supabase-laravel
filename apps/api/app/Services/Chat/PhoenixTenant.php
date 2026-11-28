<?php

declare(strict_types=1);

namespace App\Services\Chat;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SupabaseLaravel\Auth\Services\KeyManager;

/**
 * The tenant of the current project (or of the installation) on the
 * Supabase Realtime (Phoenix) server, kept in step with the API: its
 * `jwt_jwks` is the JWKS of the API (/auth/v1/.well-known/jwks.json), so the
 * server verifies the ES256 access tokens that a stock supabase-js client
 * sends with `phx_join` / `access_token`, next to its HS256 `jwt_secret`
 * (what PhoenixRealtime signs with: grant tokens, service token, anon key).
 *
 * The secret is never sent here: it is given when the tenant is created, and
 * the server takes any `jwt_secret` it receives as a change (it stores it
 * encrypted), which disconnects every socket of the tenant. A `jwt_jwks`
 * that differs disconnects them too (the clients join again by themselves);
 * the same key set changes nothing.
 *
 * The server keeps the key set itself (`jwt_jwks` is a JWK set, not an
 * address it fetches): push it again after every new signing key (standby
 * or rotation; the standby key is already published, so pushing after
 * `supabase-auth:keys generate` and before the rotation keeps every token
 * valid), and after every restart of a server that seeds its tenant
 * (SEED_SELF_HOST deletes and recreates `realtime-dev` from API_JWT_SECRET
 * and API_JWT_JWKS).
 *
 * Only an existing tenant is updated: creating one needs the database
 * settings of its postgres_cdc_rls extension, which the operator gives.
 */
class PhoenixTenant
{
    /** The members of a public JWK that are sent; anything else (a private part) never leaves. */
    private const PUBLIC_MEMBERS = ['kty', 'crv', 'x', 'y', 'n', 'e', 'kid', 'alg', 'use', 'key_ops'];

    /**
     * The migrations that write the policies of realtime.messages: they do
     * nothing while the server has not created that table yet, and a
     * migration already run is never run again.
     */
    private const POLICY_MIGRATIONS = [
        '2026_11_13_180000_add_chat_rooms_policy.php',
        '2026_11_13_190000_add_realtime_topics_policy.php',
    ];

    public function __construct(
        private readonly PhoenixRealtime $phoenix,
        private readonly KeyManager $keys,
    ) {}

    /**
     * The key set the tenant must hold: the keys the API publishes
     * (current, previous, standby), their public members only.
     *
     * @return array{keys: list<array<string, mixed>>}
     */
    public function jwks(): array
    {
        $keys = [];

        foreach ($this->keys->jwks()['keys'] as $key) {
            if (is_string($key['kid'] ?? null)) {
                $keys[] = array_intersect_key($key, array_flip(self::PUBLIC_MEMBERS));
            }
        }

        return ['keys' => $keys];
    }

    /**
     * Pushes the key set to the tenant (a tenant only exists here with its
     * secret: without one, nothing is pushed).
     *
     * @return array{tenant: string, kids: list<string>}
     *
     * @throws RuntimeException nothing to push to, the tenant is missing, or the server refused
     */
    public function sync(): array
    {
        $url = rtrim((string) config('chat.phoenix.url'), '/');
        $tenant = $this->phoenix->tenantName();
        $secret = $this->phoenix->secret();

        if ($url === '' || $this->adminSecret() === '') {
            throw new RuntimeException('Set CHAT_PHOENIX_URL and CHAT_PHOENIX_JWT_SECRET (or CHAT_PHOENIX_ADMIN_SECRET) first.');
        }

        if ($tenant === '' || $secret === '') {
            throw new RuntimeException('No realtime tenant here: set CHAT_PHOENIX_TENANT (installation) or projects:realtime-tenant (project) first.');
        }

        $jwks = $this->jwks();
        $endpoint = $url.'/api/tenants/'.rawurlencode($tenant);

        try {
            $found = $this->request()->get($endpoint);

            if ($found->status() === 404) {
                throw new RuntimeException("The tenant {$tenant} does not exist on the realtime server: create it there first (with the settings of its database), then run this again.");
            }

            if ($found->failed()) {
                throw new RuntimeException("The realtime server refused to read the tenant {$tenant} (HTTP {$found->status()}): check CHAT_PHOENIX_ADMIN_SECRET.");
            }

            $saved = $this->request()->put($endpoint, ['tenant' => ['jwt_jwks' => $jwks]]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('The realtime server could not be reached: '.$exception->getMessage(), 0, $exception);
        }

        if ($saved->failed()) {
            throw new RuntimeException("The realtime server refused to update the tenant {$tenant} (HTTP {$saved->status()}).");
        }

        return ['tenant' => $tenant, 'kids' => array_map(static fn (array $key): string => (string) $key['kid'], $jwks['keys'])];
    }

    /**
     * Re-creates the policies of realtime.messages in the current database
     * (each migration drops and creates its own, so running this again
     * changes nothing). False while the server has not created the table.
     */
    public function applyPolicies(): bool
    {
        if (DB::connection()->getDriverName() !== 'pgsql'
            || DB::selectOne("select to_regclass('realtime.messages') is not null as ready")?->ready !== true) {
            return false;
        }

        foreach (self::POLICY_MIGRATIONS as $file) {
            $migration = require database_path('migrations/'.$file);

            if ($migration instanceof Migration && method_exists($migration, 'up')) {
                $migration->up();
            }
        }

        return true;
    }

    /**
     * The administration API of the server (/api/tenants) takes a token
     * signed with its own API_JWT_SECRET, never with the secret of a tenant.
     */
    private function request(): PendingRequest
    {
        $now = now()->getTimestamp();

        return Http::timeout(max(5, (int) config('chat.phoenix.timeout', 3)))
            ->acceptJson()
            ->withToken(PhoenixRealtime::hs256(['role' => 'service_role', 'iss' => 'supabase-laravel', 'iat' => $now, 'exp' => $now + 60], $this->adminSecret()));
    }

    private function adminSecret(): string
    {
        $secret = (string) config('chat.phoenix.admin_secret');

        return $secret !== '' ? $secret : (string) config('chat.phoenix.jwt_secret');
    }
}
