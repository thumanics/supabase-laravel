<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Model;
use SupabaseLaravel\Auth\Contracts\PurposeAwareSmsSender;
use SupabaseLaravel\Auth\Contracts\SmsSender;
use SupabaseLaravel\Auth\Support\UserRepresentation;
use SupabaseLaravel\Auth\Support\Users;

/**
 * One-time codes sent by text message.
 *
 * - `signin`: an account signs in with the code sent to its phone. Only a
 *   number the account PROVED it holds (phone_verified_at) is accepted:
 *   otherwise whoever owns a number somebody typed by mistake would open
 *   that account.
 * - `verify`: a signed-in account proves it holds the number of its profile.
 *
 * A code is kept hashed, for a few minutes, usable once, and dropped after
 * a few wrong attempts.
 */
class PhoneOtpService
{
    public const SIGN_IN = 'signin';

    public const VERIFY = 'verify';

    public function __construct(
        private readonly Cache $cache,
        private readonly Config $config,
        private readonly SmsSender $sender,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->config->get('supabase-auth.sms.enabled', false);
    }

    /** `06 12 34 56 78` is not a number the world can dial: E.164 only (`+33612345678`, `0033…`). */
    public function normalize(?string $phone): ?string
    {
        $digits = preg_replace('/[\s().-]+/', '', (string) $phone) ?? '';
        $digits = str_starts_with($digits, '00') ? '+'.substr($digits, 2) : $digits;

        return preg_match('/^\+[1-9]\d{6,14}$/', $digits) === 1 ? $digits : null;
    }

    /** The account that may sign in with this number: exactly one, with the number verified. */
    public function accountFor(string $phone): ?Authenticatable
    {
        $provider = Users::provider();

        if (! $provider instanceof EloquentUserProvider) {
            return null;
        }

        $matches = $provider->createModel()->newQuery()->where('phone', $phone)->whereNotNull('phone_verified_at')->limit(2)->get();

        return $matches->count() === 1 && $matches->first() instanceof Authenticatable ? $matches->first() : null;
    }

    /**
     * Sends a new code (the previous one of that number and purpose stops working).
     *
     * @throws \Throwable when the provider refuses or cannot be reached
     */
    public function send(string $phone, string $purpose, Authenticatable $user): void
    {
        $length = max(4, min(10, (int) $this->config->get('supabase-auth.sms.code_length', 6)));
        $code = '';
        for ($index = 0; $index < $length; $index++) {
            $code .= (string) random_int(0, 9);
        }

        $ttl = max(60, (int) $this->config->get('supabase-auth.sms.ttl_seconds', 300));
        $this->cache->put($this->key($phone, $purpose), [
            'hash' => hash_hmac('sha256', $code, (string) $this->config->get('app.key')),
            'user' => $user->getAuthIdentifier(),
            'attempts' => 0,
        ], $ttl);

        $text = str_replace(
            [':code', ':app', ':minutes'],
            [$code, (string) $this->config->get('app.name', 'App'), (string) intdiv($ttl, 60)],
            (string) $this->config->get('supabase-auth.sms.template', ':app: your code is :code (valid :minutes min).'),
        );

        // A sender that logs messages is told this one is a sign-in code, which it must never keep.
        if ($this->sender instanceof PurposeAwareSmsSender) {
            $this->sender->sendFor('otp', $phone, $text);

            return;
        }

        $this->sender->send($phone, $text);
    }

    /**
     * The id of the account the code was sent for, when the code is the
     * right one; the code is then spent. A wrong code counts an attempt.
     *
     * Read, compare and update happen under a lock: two requests sent at
     * the same instant can neither both spend the code nor both count as
     * the same attempt.
     */
    public function consume(string $phone, string $purpose, string $code): int|string|null
    {
        $key = $this->key($phone, $purpose);

        return $this->locked($key, function () use ($key, $code): int|string|null {
            $pending = $this->cache->get($key);

            if (! is_array($pending)) {
                return null;
            }

            $expected = (string) ($pending['hash'] ?? '');
            $given = hash_hmac('sha256', trim($code), (string) $this->config->get('app.key'));

            if (! hash_equals($expected, $given)) {
                $attempts = (int) ($pending['attempts'] ?? 0) + 1;

                if ($attempts >= max(1, (int) $this->config->get('supabase-auth.sms.max_attempts', 5))) {
                    $this->cache->forget($key);
                } else {
                    $this->cache->put($key, ['attempts' => $attempts] + $pending, max(60, (int) $this->config->get('supabase-auth.sms.ttl_seconds', 300)));
                }

                return null;
            }

            $this->cache->forget($key);

            return $pending['user'] ?? null;
        });
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function locked(string $key, \Closure $callback): mixed
    {
        $store = $this->cache->getStore();

        // Every cache store used in production (redis, database, memcached)
        // provides locks; one that does not is a local file or array store.
        return $store instanceof LockProvider
            ? $store->lock($key.':lock', 10)->block(5, $callback)
            : $callback();
    }

    /**
     * The number of the profile is proven. An anonymous user becomes a
     * permanent one, as when it confirms an address (GoTrue).
     */
    public function markVerified(Authenticatable $user): void
    {
        if ($user instanceof Model) {
            $anonymous = UserRepresentation::isAnonymous($user);

            $user->forceFill(['phone_verified_at' => now()] + ($anonymous ? ['is_anonymous' => false] : []))->saveQuietly();
        }
    }

    private function key(string $phone, string $purpose): string
    {
        return 'supabase-auth:sms-otp:'.$purpose.':'.hash('sha256', $phone);
    }
}
