<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\User;
use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectSecrets;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The Supabase Realtime (Phoenix) server, for the chat: the changes of the
 * messages are sent ONCE to the room of their channel (`chat:{channel id}`),
 * whatever its number of members, instead of once per subscriber over the
 * Pusher path. Joining a room is decided by the server itself, from a row
 * policy on realtime.messages (migration add_chat_rooms_policy): only the
 * members of the channel.
 *
 * Off unless config chat.phoenix.enabled; nothing else changes then.
 *
 * Several projects on one installation (registry mode): a project other than
 * the installation talks to ITS tenant of the server (`realtime_tenant` of
 * the registry: the first label of the host) and signs with ITS secret
 * (project secret `realtime_jwt_secret`), so what it broadcasts only reaches
 * its own subscribers and its tokens open nothing elsewhere. Without a tenant
 * or a secret it has no realtime at all: never the tenant or the secret of
 * the installation.
 */
class PhoenixRealtime
{
    public const EVENT = 'postgres_changes';

    /** `iat` of the anon key (2026-01-01 00:00 UTC): fixed, so the key is the same at every call. */
    public const ANON_KEY_ISSUED_AT = 1767225600;

    /** `exp` of the anon key (2036-01-01 00:00 UTC), like the ten years of a Supabase legacy anon key. */
    public const ANON_KEY_EXPIRES_AT = 2082758400;

    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectSecrets $secrets,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('chat.phoenix.enabled') && $this->secret() !== '' && (string) config('chat.phoenix.url') !== '';
    }

    /**
     * The Host header sent to the server (it picks its tenant from the first
     * label); empty: the host of the address.
     */
    public function host(): string
    {
        $host = (string) config('chat.phoenix.host');
        $tenant = $this->tenant();

        if ($tenant === null) {
            return $host;
        }

        return self::hostOfTenant($host !== '' ? $host : self::authority((string) config('chat.phoenix.url')), $tenant);
    }

    /** What the browser opens: the socket of the tenant of the project. */
    public function wsUrl(): string
    {
        $url = (string) config('chat.phoenix.ws_url');
        $tenant = $this->tenant();
        $authority = self::authority($url);

        if ($tenant === null || $authority === '') {
            return $url;
        }

        $position = (int) strpos($url, $authority);

        return substr($url, 0, $position).self::hostOfTenant($authority, $tenant).substr($url, $position + strlen($authority));
    }

    /**
     * The name the server knows the tenant by (its `external_id`): the one
     * of the project, else config chat.phoenix.tenant, else the first label
     * of the host the API sends (`realtime-dev.supabase-realtime` ->
     * `realtime-dev`). '' when none can be told (an address, a single name,
     * a project without a tenant).
     */
    public function tenantName(): string
    {
        $tenant = $this->tenant();

        if ($tenant !== null) {
            return $tenant;
        }

        $configured = strtolower(trim((string) config('chat.phoenix.tenant')));

        if ($configured !== '') {
            return self::isTenant($configured) ? $configured : '';
        }

        $authority = (string) config('chat.phoenix.host');
        $host = explode(':', $authority !== '' ? $authority : self::authority((string) config('chat.phoenix.url')), 2)[0];
        $labels = explode('.', strtolower($host));

        if (count($labels) < 2 || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return '';
        }

        return self::isTenant($labels[0]) ? $labels[0] : '';
    }

    /**
     * The anon key of the realtime server, what the legacy `anon` JWT is to
     * Supabase: role `anon`, signed with the secret of the tenant, for the
     * `apikey` a stock @supabase/supabase-js client presents in the address
     * of the socket (the server only takes a JWT of its tenant there). The
     * same for one secret (fixed `iat` and `exp`); a new secret of the
     * tenant revokes it. It opens what the role `anon` may read, nothing
     * more.
     */
    public function anonKey(): string
    {
        $claims = ['role' => 'anon'];

        if (($project = $this->project()) !== null) {
            $claims['ref'] = $project->ref;
        }

        return $this->signClaims($claims + ['iss' => 'supabase-laravel', 'iat' => self::ANON_KEY_ISSUED_AT, 'exp' => self::ANON_KEY_EXPIRES_AT]);
    }

    public static function topic(string $channelId): string
    {
        return 'chat:'.$channelId;
    }

    /**
     * Short-lived token a signed-in account presents to the server: the
     * role `authenticated` and its id, which the row policy reads.
     *
     * `$topics`: the private topics the account was granted (the server
     * checks that list, see the migration add_realtime_topics_policy).
     *
     * @param  list<string>  $topics
     * @return array{token: string, expires_in: int}
     */
    public function tokenFor(User $user, array $topics = []): array
    {
        $ttl = max(60, (int) config('chat.phoenix.token_ttl', 600));
        $claims = ['role' => 'authenticated', 'sub' => (string) $user->getKey()] + ($topics === [] ? [] : ['topics' => $topics]);

        if (($project = $this->project()) !== null) {
            $claims['ref'] = $project->ref;
        }

        return ['token' => $this->sign($claims, $ttl), 'expires_in' => $ttl];
    }

    /**
     * Sends a change to the room of its channel. A failure is logged and
     * never interrupts the caller (the listener, the other consumers).
     *
     * @param  array<string, mixed>  $payload
     */
    public function broadcast(string $channelId, array $payload): bool
    {
        return $this->broadcastMany([[$channelId, $payload]]);
    }

    /**
     * Sends several changes in as few requests as possible (100 per request).
     *
     * @param  list<array{0: string, 1: array<string, mixed>}>  $changes  [channel id, payload]
     */
    public function broadcastMany(array $changes): bool
    {
        $sent = true;

        foreach (array_chunk($changes, 100) as $chunk) {
            $sent = $this->send(array_map(static fn (array $change): array => [
                'topic' => self::topic($change[0]),
                'event' => self::EVENT,
                'payload' => $change[1],
                'private' => true,
            ], $chunk)) && $sent;
        }

        return $sent;
    }

    /**
     * Posts messages `{topic, event, payload, private}` to the server.
     *
     * @param  list<array<string, mixed>>  $messages
     */
    public function send(array $messages): bool
    {
        // A project without a tenant of its own sends nothing, anywhere.
        if ($this->project() !== null && $this->secret() === '') {
            return false;
        }

        try {
            $request = Http::timeout((int) config('chat.phoenix.timeout', 3))
                ->withToken($this->sign(['role' => 'service_role'], 60))
                ->acceptJson();

            // The server picks its tenant from the first label of the host.
            if (($host = $this->host()) !== '') {
                $request = $request->withHeaders(['Host' => $host]);
            }

            $response = $request->post(rtrim((string) config('chat.phoenix.url'), '/').'/api/broadcast', ['messages' => $messages]);

            if ($response->failed()) {
                Log::warning('chat: the realtime server refused a broadcast', ['status' => $response->status()]);
            }

            return $response->successful();
        } catch (Throwable $exception) {
            Log::warning('chat: the realtime server could not be reached', ['error' => $exception->getMessage()]);

            return false;
        }
    }

    /**
     * HS256 token with the secret shared with the server (API_JWT_SECRET).
     *
     * @param  array<string, mixed>  $claims
     */
    public function sign(array $claims, int $ttl): string
    {
        $now = now()->getTimestamp();

        return $this->signClaims($claims + ['iss' => 'supabase-laravel', 'iat' => $now, 'exp' => $now + $ttl]);
    }

    /**
     * HS256 secret of the tenant: the project secret `realtime_jwt_secret`
     * ('' without a tenant), or chat.phoenix.jwt_secret for the installation.
     */
    public function secret(): string
    {
        $project = $this->project();

        if ($project === null) {
            return (string) config('chat.phoenix.jwt_secret');
        }

        return $this->tenant() === '' ? '' : (string) $this->secrets->get($project, ProjectSecrets::REALTIME_JWT_SECRET);
    }

    /**
     * @param  array<string, mixed>  $claims  complete, `exp` included
     */
    private function signClaims(array $claims): string
    {
        if ($this->project() !== null && $this->secret() === '') {
            throw new RuntimeException('The project has no realtime tenant: nothing is signed for it.');
        }

        return self::hs256($claims, $this->secret());
    }

    /**
     * A compact HS256 JWT of these claims, as is.
     *
     * @param  array<string, mixed>  $claims
     */
    public static function hs256(array $claims, string $secret): string
    {
        $segments = [
            self::encode(['alg' => 'HS256', 'typ' => 'JWT']),
            self::encode($claims),
        ];
        $signature = hash_hmac('sha256', implode('.', $segments), $secret, true);

        return implode('.', $segments).'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function encode(array $data): string
    {
        return rtrim(strtr(base64_encode((string) json_encode($data, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    }

    /** The project that must use a tenant of its own; null: the settings of the installation apply. */
    private function project(): ?Project
    {
        if (! $this->context->isRegistry() || $this->context->depth() === 0) {
            return null;
        }

        $project = $this->context->current();

        return $this->context->isInstallation($project) ? null : $project;
    }

    /** Tenant of the project ('' when it has none); null for the installation. */
    private function tenant(): ?string
    {
        $project = $this->project();

        if ($project === null) {
            return null;
        }

        $tenant = strtolower(trim((string) $project->realtimeTenant));

        return self::isTenant($tenant) ? $tenant : '';
    }

    /** One host label: what the server can take a tenant name from. */
    private static function isTenant(string $name): bool
    {
        return preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $name) === 1;
    }

    /** host[:port] of a URL. */
    private static function authority(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);

        return is_string($host) ? $host.(is_int($port) ? ':'.$port : '') : '';
    }

    /**
     * The same host with the tenant as its first label
     * (`realtime-dev.example.org:4000` -> `<tenant>.example.org:4000`); a
     * single name or an address becomes the tenant alone.
     */
    private static function hostOfTenant(string $authority, string $tenant): string
    {
        [$host, $port] = array_pad(explode(':', $authority, 2), 2, null);
        $labels = explode('.', (string) $host);

        if (count($labels) < 2 || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $tenant.($port === null ? '' : ':'.$port);
        }

        $labels[0] = $tenant;

        return implode('.', $labels).($port === null ? '' : ':'.$port);
    }
}
