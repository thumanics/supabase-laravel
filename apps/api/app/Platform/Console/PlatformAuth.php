<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Models\Platform\PlatformSession;
use App\Models\Platform\PlatformUser;
use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Services\Totp;
use Throwable;

/**
 * Sign-in of the platform administrators, for the console only. Nothing here
 * is a guard of the application: no `Auth::guard()`, no Sanctum, no session
 * of a project. An administrator is a row of `platform_users` (registry) and
 * a session is a row of `platform_sessions`, known by the sha256 of an opaque
 * token the console host hands out in a host-only cookie.
 *
 * Password, then a TOTP code, always: an account without a confirmed
 * authenticator enrolls one before it gets its first session. Failures of a
 * sign-in (password or code) are counted per account, under a lock of its
 * row, and lock it for a while; those of a re-authentication are counted on
 * the session.
 */
class PlatformAuth
{
    /** The dummy hash when the cache cannot keep it. */
    private static ?string $dummyHash = null;

    public function __construct(
        private readonly Config $config,
        private readonly Hasher $hasher,
        private readonly Cache $cache,
    ) {}

    public function createUser(string $email, string $name, string $password): PlatformUser
    {
        return PlatformUser::query()->create([
            'email' => self::normalizeEmail($email),
            'name' => $name,
            'password' => $password,
        ]);
    }

    /**
     * First step: the password. The answer is a short-lived challenge the
     * second step exchanges for a session, with the secret to enroll when the
     * account has no confirmed authenticator yet.
     *
     * Unknown, disabled, locked or wrong password: one answer
     * (`invalid_credentials`) after exactly one hash check. A locked account
     * never says so: that would confirm the password to who tries it.
     *
     * @return array{challenge: string, enrollment: array{secret: string, uri: string}|null}
     *
     * @throws PlatformAuthFailure
     */
    public function attempt(string $email, string $password, ?string $ip, ?string $userAgent): array
    {
        $dummy = $this->dummyHash();
        $id = PlatformUser::query()->where('email', self::normalizeEmail($email))->value('id');

        // null: refused before any check; false: wrong password (counted).
        $result = $id === null ? null : $this->transaction(function () use ($id, $password, $ip, $userAgent): array|false|null {
            $user = $this->lockUser((int) $id);

            if ($user === null || $user->disabled_at !== null || $user->isLocked()) {
                return null;
            }

            if (! $this->hasher->check($password, $user->password)) {
                $this->failed($user);

                return false;
            }

            $enrollment = null;

            if (! $user->hasTotp()) {
                // A new secret at each try: one shown to somebody else before is worth nothing.
                $secret = $this->totp()->generateSecret();
                $user->forceFill(['totp_secret' => $secret, 'totp_confirmed_at' => null, 'totp_last_counter' => null])->save();
                $enrollment = [
                    'secret' => $secret,
                    'uri' => $this->totp()->uri($secret, (string) $this->config->get('projects.console.totp_issuer', 'Platform console'), $user->email),
                ];
            }

            PlatformSession::query()
                ->where('platform_user_id', $user->id)
                ->where(fn ($query) => $query->where('state', PlatformSession::PENDING)->orWhere('expires_at', '<', Carbon::now()))
                ->delete();

            $challenge = Str::random(48);

            PlatformSession::query()->create([
                'platform_user_id' => $user->id,
                'hash' => hash('sha256', $challenge),
                'state' => PlatformSession::PENDING,
                'ip' => $ip,
                'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 512),
                'expires_at' => Carbon::now()->addMinutes($this->minutes('challenge_minutes', 5)),
            ]);

            return ['challenge' => $challenge, 'enrollment' => $enrollment];
        });

        if ($result === null) {
            $this->hasher->check($password, $dummy);
        }

        if (! is_array($result)) {
            throw new PlatformAuthFailure('invalid_credentials');
        }

        return $result;
    }

    /**
     * Second step: the code of the authenticator. The challenge is spent and
     * a new token is issued for the session.
     *
     * @return array{token: string, session: PlatformSession}
     *
     * @throws PlatformAuthFailure
     */
    public function verifyTotp(string $challenge, string $code, ?string $ip, ?string $userAgent): array
    {
        $found = $this->find($challenge, PlatformSession::PENDING);

        if ($found === null) {
            throw new PlatformAuthFailure('invalid_challenge');
        }

        $result = $this->transaction(function () use ($found, $code, $ip, $userAgent): array|string {
            $user = $this->lockUser($found->platform_user_id);
            $pending = PlatformSession::query()->whereKey($found->id)->where('state', PlatformSession::PENDING)->lockForUpdate()->first();

            if ($pending === null || $user === null || $user->disabled_at !== null || $user->isLocked()) {
                return 'invalid_challenge';
            }

            if (! $this->acceptCode($user, $code)) {
                $this->failed($user);

                return 'invalid_code';
            }

            $pending->delete();

            $token = Str::random(64);
            $now = Carbon::now();

            $user->forceFill([
                'totp_confirmed_at' => $user->totp_confirmed_at ?? $now,
                'failed_attempts' => 0,
                'locked_until' => null,
                'last_login_at' => $now,
            ])->save();

            $session = PlatformSession::query()->create([
                'platform_user_id' => $user->id,
                'hash' => hash('sha256', $token),
                'state' => PlatformSession::ACTIVE,
                'ip' => $ip,
                'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 512),
                // Signing in is an authentication as recent as it gets.
                'reauthenticated_at' => $now,
                'last_seen_at' => $now,
                'expires_at' => $now->copy()->addMinutes($this->minutes('session_minutes', 480)),
            ]);

            return ['token' => $token, 'session' => $session->setRelation('user', $user)];
        });

        if (! is_array($result)) {
            throw new PlatformAuthFailure($result);
        }

        return $result;
    }

    /**
     * The live session of a presented token, or null: unknown, expired, idle
     * for too long, or of a disabled account.
     */
    public function resolve(?string $token): ?PlatformSession
    {
        $session = is_string($token) ? $this->find($token, PlatformSession::ACTIVE) : null;
        $user = $session?->user;

        if ($session === null || $user === null || $user->disabled_at !== null) {
            return null;
        }

        $now = Carbon::now();
        $idle = $this->minutes('idle_minutes', 30);

        if ($session->last_seen_at !== null && $session->last_seen_at->lt($now->copy()->subMinutes($idle))) {
            $session->delete();

            return null;
        }

        // At most one write per minute and session.
        if ($session->last_seen_at === null || $session->last_seen_at->lt($now->copy()->subMinute())) {
            $session->forceFill(['last_seen_at' => $now])->saveQuietly();
        }

        return $session;
    }

    /**
     * CSRF token of the session: derived from what only the registry holds
     * (the hash of the session token) with the application key, so the
     * console can read it again after a reload and nothing more is stored.
     */
    public function csrfToken(PlatformSession $session): string
    {
        return hash_hmac('sha256', 'console-csrf|'.$session->hash, (string) $this->config->get('app.key'));
    }

    public function csrfMatches(PlatformSession $session, ?string $token): bool
    {
        return is_string($token) && $token !== '' && hash_equals($this->csrfToken($session), $token);
    }

    /**
     * Password AND code again, for the sensitive actions. The failures are
     * counted on the session, never on the account: the lock anybody can put
     * on an account by failing to sign in does not stop who is signed in, and
     * a session that fails too often ends without locking the account.
     *
     * @throws PlatformAuthFailure
     */
    public function reauthenticate(PlatformSession $session, string $password, string $code): void
    {
        $reason = $this->transaction(function () use ($session, $password, $code): ?string {
            $user = $this->lockUser($session->platform_user_id);
            $live = PlatformSession::query()->whereKey($session->id)->where('state', PlatformSession::ACTIVE)->lockForUpdate()->first();

            if ($live === null || $user === null || $user->disabled_at !== null) {
                return 'invalid_credentials';
            }

            $reason = match (true) {
                ! $this->hasher->check($password, $user->password) => 'invalid_credentials',
                ! $this->acceptCode($user, $code) => 'invalid_code',
                default => null,
            };

            if ($reason === null) {
                $live->forceFill(['failed_attempts' => 0, 'reauthenticated_at' => Carbon::now()])->save();

                return null;
            }

            $attempts = (int) $live->failed_attempts + 1;

            if ($attempts >= $this->maxAttempts()) {
                // The one who holds this session failed too often: it ends here.
                $live->delete();
            } else {
                $live->forceFill(['failed_attempts' => $attempts])->save();
            }

            return $reason;
        });

        if ($reason !== null) {
            throw new PlatformAuthFailure($reason);
        }

        $session->refresh();
    }

    public function recentlyAuthenticated(PlatformSession $session): bool
    {
        return $session->reauthenticated_at !== null
            && $session->reauthenticated_at->gte(Carbon::now()->subMinutes($this->minutes('reauth_minutes', 10)));
    }

    public function logout(PlatformSession $session): void
    {
        $session->delete();
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Fixed parameters (6 digits, 30 s, one step of drift): never the
     * settings a project can tune for its own users.
     */
    public function totp(): Totp
    {
        return new Totp(6, 30, 1);
    }

    private function find(string $token, string $state): ?PlatformSession
    {
        if (preg_match('/\A[A-Za-z0-9]{40,80}\z/', $token) !== 1) {
            return null;
        }

        return PlatformSession::query()
            ->with('user')
            ->where('hash', hash('sha256', $token))
            ->where('state', $state)
            ->where('expires_at', '>', Carbon::now())
            ->first();
    }

    /**
     * Runs on the registry connection and commits before anything is thrown:
     * a refusal keeps what it counted.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function transaction(Closure $work): mixed
    {
        return PlatformUser::query()->getConnection()->transaction($work);
    }

    /** The row of the account, locked until the transaction ends: no two requests count or check at once. */
    private function lockUser(int $id): ?PlatformUser
    {
        return PlatformUser::query()->whereKey($id)->lockForUpdate()->first();
    }

    /**
     * A code is accepted once (the account row is locked by the caller).
     */
    private function acceptCode(PlatformUser $user, string $code): bool
    {
        $secret = $user->totp_secret;
        $counter = $secret === null ? null : $this->totp()->matchingCounter($secret, $code);

        if ($counter === null || ($user->totp_last_counter !== null && $user->totp_last_counter >= $counter)) {
            return false;
        }

        $user->forceFill(['totp_last_counter' => $counter])->save();

        return true;
    }

    /** One more failed sign-in of the account (its row is locked by the caller). */
    private function failed(PlatformUser $user): void
    {
        $attempts = (int) $user->failed_attempts + 1;

        if ($attempts < $this->maxAttempts()) {
            $user->forceFill(['failed_attempts' => $attempts])->save();

            return;
        }

        $user->forceFill([
            'failed_attempts' => 0,
            'locked_until' => Carbon::now()->addMinutes($this->minutes('lock_minutes', 15)),
        ])->save();

        // Logins in progress end with the lock. The open sessions stay:
        // anybody can fail a login, and must not sign the administrator out.
        PlatformSession::query()->where('platform_user_id', $user->id)->where('state', PlatformSession::PENDING)->delete();
    }

    private function maxAttempts(): int
    {
        return max(1, (int) $this->config->get('projects.console.max_attempts', 5));
    }

    /**
     * Hash of nothing in particular, checked when the sign-in is refused
     * before the password is looked at: made once (at the configured cost)
     * and kept, so every refusal costs one check and no hashing.
     */
    private function dummyHash(): string
    {
        $key = 'platform-console-dummy-hash:'.sha1((string) json_encode($this->config->get('hashing')));

        try {
            $hash = $this->cache->rememberForever($key, fn (): string => $this->hasher->make(Str::random(32)));
        } catch (Throwable) {
            $hash = null;
        }

        return is_string($hash) && $hash !== '' ? $hash : (self::$dummyHash ??= $this->hasher->make(Str::random(32)));
    }

    private function minutes(string $key, int $default): int
    {
        return max(1, (int) $this->config->get('projects.console.'.$key, $default));
    }
}
