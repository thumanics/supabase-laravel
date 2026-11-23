<?php

declare(strict_types=1);

namespace App\Services\AuthHooks;

use App\Models\AuthHook;
use App\Services\Vault\Vault;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use SupabaseLaravel\Rls\RlsManager;
use Throwable;

/**
 * The auth hooks (Supabase: Auth Hooks). Five hook points, each off until an
 * administrator turns it on from the studio with one of two implementations:
 * a PostgreSQL function `schema.function(event jsonb) returns jsonb` or a
 * signed https webhook.
 *
 *   before_user_created   may refuse a sign-up, with a message
 *   custom_access_token   may add claims to the access token
 *   post_login            is told about a sign-in (its answer is ignored)
 *   send_email            sends the e-mail instead of the mailer
 *   send_sms              sends the text message instead of the provider
 *
 * dispatch() returns what the hook answered, or null when the hook is off or
 * failed and is configured to let the request through. It throws
 * AuthHookRefused when the hook failed and is configured to refuse, and for
 * a refusal the hook itself decided (before_user_created). A failure is
 * logged with its reason, never with the event or a secret.
 */
class AuthHooks
{
    public const BEFORE_USER_CREATED = 'before_user_created';

    public const CUSTOM_ACCESS_TOKEN = 'custom_access_token';

    public const POST_LOGIN = 'post_login';

    public const SEND_EMAIL = 'send_email';

    public const SEND_SMS = 'send_sms';

    /** @var array<string, string> hook => failure mode when nothing is stored */
    public const HOOKS = [
        self::BEFORE_USER_CREATED => AuthHook::DENY,
        self::CUSTOM_ACCESS_TOKEN => AuthHook::DENY,
        self::POST_LOGIN => AuthHook::ALLOW,
        self::SEND_EMAIL => AuthHook::DENY,
        self::SEND_SMS => AuthHook::DENY,
    ];

    /** Claims of the access token a hook can neither change nor remove. */
    public const PROTECTED_CLAIMS = [
        'iss', 'aud', 'sub', 'role', 'exp', 'iat', 'nbf', 'jti', 'session_id', 'aal',
        // Read by the row policies, the realtime server and the scope checks.
        'email', 'app_metadata', 'user_metadata', 'is_anonymous', 'topics', 'amr', 'scope',
    ];

    public const CACHE_KEY = 'auth-hooks.config';

    public function __construct(
        private readonly PostgresHookRunner $postgres,
        private readonly HttpHookRunner $http,
        private readonly Vault $vault,
        private readonly Cache $cache,
        private readonly RlsManager $rls,
        private readonly LoggerInterface $log,
    ) {}

    public static function exists(string $hook): bool
    {
        return isset(self::HOOKS[$hook]);
    }

    /** Name of the signing secret of a webhook in the vault. */
    public static function secretName(string $hook): string
    {
        return 'auth-hook.'.str_replace('_', '-', $hook).'.secret';
    }

    /**
     * The effective configuration of a hook: what is stored, else the defaults (off).
     *
     * @return array{enabled: bool, type: string, target: ?string, failure_mode: string, timeout_ms: int}
     */
    public function config(string $hook): array
    {
        return $this->all()[$hook] ?? [
            'enabled' => false,
            'type' => AuthHook::TYPE_POSTGRES,
            'target' => null,
            'failure_mode' => self::HOOKS[$hook] ?? AuthHook::DENY,
            'timeout_ms' => (int) config('auth-hooks.timeout_ms.default', 2000),
        ];
    }

    public function enabled(string $hook): bool
    {
        return self::exists($hook) && $this->config($hook)['enabled'];
    }

    /**
     * Runs the hook for a real request.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>|null the answer, or null when the hook is off or failed open
     *
     * @throws AuthHookRefused
     */
    public function dispatch(string $hook, array $event): ?array
    {
        if (! self::exists($hook)) {
            return null;
        }

        $config = $this->config($hook);

        if (! $config['enabled']) {
            return null;
        }

        try {
            return $this->call($hook, $config, $event);
        } catch (HookError $error) {
            $this->failed($hook, $error);

            return null;
        }
    }

    /**
     * A hook failed (it could not be called, or its answer is not usable):
     * logged, then the request goes on or is refused as the hook is configured.
     *
     * @throws AuthHookRefused
     */
    public function failed(string $hook, HookError $error): void
    {
        $config = $this->config($hook);

        $this->log->warning('auth hook failed', [
            'hook' => $hook,
            'type' => $config['type'],
            'reason' => $error->reason,
            'detail' => $error->getMessage(),
            'failure_mode' => $config['failure_mode'],
        ]);

        if ($config['failure_mode'] !== AuthHook::ALLOW) {
            throw AuthHookRefused::failed($hook);
        }
    }

    /**
     * Runs the hook as it is configured, enabled or not, with a sample
     * event: the "test" button of the studio. Never throws.
     *
     * @return array{ok: bool, duration_ms: int, response: array<string, mixed>|null, reason: ?string, detail: ?string}
     */
    public function test(string $hook): array
    {
        $started = hrtime(true);
        $response = null;
        $reason = null;
        $detail = null;

        try {
            $response = $this->call($hook, $this->config($hook), $this->sampleEvent($hook));
        } catch (HookError $error) {
            $reason = $error->reason;
            $detail = mb_substr($error->getMessage(), 0, 500);
        } catch (Throwable $exception) {
            $reason = 'error';
            $detail = class_basename($exception);
        }

        return [
            'ok' => $reason === null,
            'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            'response' => $response,
            'reason' => $reason,
            'detail' => $detail,
        ];
    }

    /**
     * What every event carries beside its own fields.
     *
     * @return array{uuid: string, time: string, name: string}
     */
    public static function metadata(string $hook): array
    {
        return ['uuid' => (string) Str::uuid(), 'time' => now()->toIso8601String(), 'name' => $hook];
    }

    /**
     * A plausible event, with made-up values: nothing of a real account.
     *
     * @return array<string, mixed>
     */
    public function sampleEvent(string $hook): array
    {
        $metadata = ['metadata' => self::metadata($hook) + ['test' => true]];
        $now = now()->getTimestamp();

        return $metadata + match ($hook) {
            self::BEFORE_USER_CREATED => ['user' => ['email' => 'test@example.com', 'first_name' => 'Test', 'last_name' => 'User', 'provider' => 'email'], 'ip_address' => '203.0.113.10'],
            self::CUSTOM_ACCESS_TOKEN => ['user_id' => '0', 'claims' => [
                'iss' => (string) config('supabase-auth.jwt.issuer'), 'aud' => 'authenticated', 'sub' => '0', 'role' => 'authenticated',
                'email' => 'test@example.com', 'session_id' => (string) Str::uuid(), 'aal' => 'aal1', 'iat' => $now, 'exp' => $now + 3600,
            ]],
            self::POST_LOGIN => ['user' => ['id' => '0', 'email' => 'test@example.com'], 'session' => ['id' => (string) Str::uuid(), 'aal' => 'aal1', 'kind' => 'token'], 'ip_address' => '203.0.113.10', 'user_agent' => 'Studio test'],
            self::SEND_EMAIL => ['email' => ['to' => ['test@example.com'], 'cc' => [], 'bcc' => [], 'from' => [(string) config('mail.from.address')], 'subject' => 'Test', 'html' => '<p>Test</p>', 'text' => 'Test']],
            self::SEND_SMS => ['sms' => ['phone' => '+10000000000', 'message' => 'Test', 'purpose' => 'other']],
            default => [],
        };
    }

    public function forgetCache(): void
    {
        $this->cache->forget(self::CACHE_KEY);
    }

    /**
     * @param  array{enabled: bool, type: string, target: ?string, failure_mode: string, timeout_ms: int}  $config
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     *
     * @throws HookError
     */
    private function call(string $hook, array $config, array $event): array
    {
        $target = (string) $config['target'];

        if ($target === '') {
            throw new HookError('misconfigured', 'The hook has no target.');
        }

        $timeout = $this->clampTimeout($config['timeout_ms']);

        if ($config['type'] === AuthHook::TYPE_POSTGRES) {
            return $this->postgres->call($target, $event, $timeout);
        }

        if ($config['type'] === AuthHook::TYPE_HTTP) {
            $secret = $this->rls->asService(fn (): ?string => $this->vault->get(self::secretName($hook), 'auth-hooks'));

            return $this->http->call($target, (string) $secret, $event, $timeout);
        }

        throw new HookError('misconfigured', 'Unknown hook type.');
    }

    public function clampTimeout(int $timeoutMs): int
    {
        return max((int) config('auth-hooks.timeout_ms.min', 100), min((int) config('auth-hooks.timeout_ms.max', 10000), $timeoutMs));
    }

    /**
     * The stored rows, cached. Read with the service role: a hook may run
     * while the `rls` middleware holds the connection as `authenticated`,
     * which has no right on this table. A read that fails is not cached and
     * throws: a hook configured to refuse must never be skipped because its
     * configuration could not be read. Only a database that does not have
     * the table yet (code deployed before its migration) has no hook.
     *
     * @return array<string, array{enabled: bool, type: string, target: ?string, failure_mode: string, timeout_ms: int}>
     */
    private function all(): array
    {
        $cached = $this->cache->get(self::CACHE_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $rows = $this->rls->asService(fn (): array => AuthHook::query()->get()->mapWithKeys(fn (AuthHook $row): array => [$row->hook => [
                'enabled' => $row->enabled,
                'type' => $row->type,
                'target' => $row->target,
                'failure_mode' => $row->failure_mode,
                'timeout_ms' => $row->timeout_ms,
            ]])->all());
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) !== '42P01') {
                throw $exception;
            }

            $rows = [];
        }

        $this->cache->put(self::CACHE_KEY, $rows, max(1, (int) config('auth-hooks.cache_ttl', 300)));

        return $rows;
    }
}
