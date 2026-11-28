<?php

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Events\Reauthenticated;
use SupabaseLaravel\Auth\Events\SessionElevated;
use SupabaseLaravel\Auth\Events\SessionRevoked;
use SupabaseLaravel\Auth\Events\SessionStarted;
use SupabaseLaravel\Auth\Models\AuthSession;

/**
 * Lifecycle of the device sessions (auth_sessions).
 *
 * A browser session is linked to the Laravel session through the key
 * SESSION_KEY; a token session is referenced by the `session_id` claim of the
 * access token (set on the request by the JWT guard). Either way the
 * resolved row is cached on the request under ATTRIBUTE_MODEL, and the team
 * contract attributes `auth.session_id` / `auth.aal` are exposed to the
 * other packages (rls builds its JWT claims from them).
 */
class SessionManager
{
    /** Request attribute set by the application when a personal access token authenticated the request. */
    public const ATTRIBUTE_ACCESS_TOKEN = 'access_token';

    /** Laravel session key holding the auth_sessions id of this browser. */
    public const SESSION_KEY = 'supabase_auth.session_id';

    public const ATTRIBUTE_SESSION_ID = 'auth.session_id';

    public const ATTRIBUTE_AAL = 'auth.aal';

    public const ATTRIBUTE_MODEL = 'supabase-auth.session';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Open a session for a user who just proved a password (or a magic link).
     *
     * @param  array{kind?: string, idle_minutes?: int|null, aal?: string, device_name?: string|null, remember?: bool, method?: string}  $options
     */
    public function start(Request $request, Authenticatable $user, array $options = []): AuthSession
    {
        $kind = $options['kind'] ?? ($request->hasSession() ? AuthSession::KIND_BROWSER : AuthSession::KIND_TOKEN);
        $idle = array_key_exists('idle_minutes', $options)
            ? $options['idle_minutes']
            : $this->defaultIdleMinutes();
        $max = config('supabase-auth.sessions.max_lifetime_minutes');

        $session = AuthSession::query()->create([
            'user_id' => $user->getAuthIdentifier(),
            'kind' => $kind,
            'aal' => $options['aal'] ?? AuthSession::AAL1,
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
            'device_name' => isset($options['device_name']) ? mb_substr((string) $options['device_name'], 0, 128) : null,
            // How the session was opened (`amr` claim); null reads as `password`.
            'auth_method' => isset($options['method']) ? mb_substr((string) $options['method'], 0, 32) : null,
            'session_hash' => $kind === AuthSession::KIND_BROWSER && $request->hasSession()
                ? hash('sha256', $request->session()->getId())
                : null,
            'idle_timeout_minutes' => $idle !== null && (int) $idle > 0 ? (int) $idle : null,
            'last_seen_at' => now(),
            'expires_at' => $max !== null && (int) $max > 0 ? now()->addMinutes((int) $max) : null,
        ]);

        if ($kind === AuthSession::KIND_BROWSER && $request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $session->id);
        }

        $this->bind($request, $session);

        SessionStarted::dispatch($session, $user);
        $this->audit->log(AuditLogger::LOGIN, $user, $session->id, [
            'kind' => $kind,
            'remember' => (bool) ($options['remember'] ?? false),
        ], $request);

        return $session;
    }

    /**
     * The session of this request, if the request carries one and it is
     * still usable. Expired or revoked sessions resolve to null (and the
     * caller decides what to do about the credential).
     */
    public function current(Request $request): ?AuthSession
    {
        $cached = $request->attributes->get(self::ATTRIBUTE_MODEL);
        if ($cached instanceof AuthSession) {
            return $cached;
        }

        $session = $this->resolve($request);

        if ($session !== null) {
            $this->bind($request, $session);
        }

        return $session;
    }

    /**
     * The row referenced by the request, usable or not.
     */
    public function resolve(Request $request): ?AuthSession
    {
        if ($request->attributes->get(self::ATTRIBUTE_ACCESS_TOKEN) !== null) {
            return null;
        }

        $id = $request->attributes->get(self::ATTRIBUTE_SESSION_ID);

        if (! is_string($id) && $request->hasSession()) {
            $id = $request->session()->get(self::SESSION_KEY);
        }

        if (! is_string($id) || $id === '') {
            return null;
        }

        return AuthSession::query()->find($id);
    }

    /**
     * Expose the session on the request (team contract attributes).
     */
    public function bind(Request $request, AuthSession $session): void
    {
        $request->attributes->set(self::ATTRIBUTE_MODEL, $session);
        $request->attributes->set(self::ATTRIBUTE_SESSION_ID, $session->id);
        $request->attributes->set(self::ATTRIBUTE_AAL, $session->aal);
    }

    public function forget(Request $request): void
    {
        $request->attributes->remove(self::ATTRIBUTE_MODEL);
        $request->attributes->remove(self::ATTRIBUTE_SESSION_ID);
        $request->attributes->remove(self::ATTRIBUTE_AAL);

        if ($request->hasSession()) {
            $request->session()->forget(self::SESSION_KEY);
        }
    }

    /**
     * Record activity, at most once per `touch_interval_seconds`.
     */
    public function touch(AuthSession $session): void
    {
        $interval = (int) config('supabase-auth.sessions.touch_interval_seconds', 60);

        if ($session->last_seen_at !== null && $session->last_seen_at->diffInSeconds(now()) < $interval) {
            return;
        }

        $session->forceFill(['last_seen_at' => now()])->save();
    }

    /**
     * A second factor was verified for this session: aal2.
     */
    public function elevate(AuthSession $session, string $factor): AuthSession
    {
        $session->forceFill([
            'aal' => AuthSession::AAL2,
            'aal_factor' => $factor,
            'verified_at' => now(),
        ])->save();

        SessionElevated::dispatch($session, $factor);

        return $session;
    }

    /**
     * Elevate the session of the given request: the e-mail OTP accepted by
     * the application, a factor or a recovery code verified through
     * /auth/v1. A browser gets a fresh Laravel session id at the same time
     * (session fixation: the id known before the second factor must not be
     * the id of the aal2 session), kept in line with the row's hash.
     */
    public function elevateCurrent(Request $request, string $factor): ?AuthSession
    {
        $session = $this->current($request);

        if ($session === null) {
            return null;
        }

        $this->elevate($session, $factor);

        if ($session->kind === AuthSession::KIND_BROWSER && $request->hasSession()) {
            // Keeps the data (SESSION_KEY among it) under a new id and
            // destroys the old one (regenerate() alone leaves it loadable,
            // and it points at this very row: it would be aal2 too).
            $request->session()->regenerate(true);
            $session->forceFill(['session_hash' => hash('sha256', $request->session()->getId())])->save();
        }

        $this->bind($request, $session);

        return $session;
    }

    public function reauthenticate(AuthSession $session, string $method): AuthSession
    {
        $session->forceFill(['reauthenticated_at' => now()])->save();

        Reauthenticated::dispatch($session, $method);
        $this->audit->log(AuditLogger::REAUTHENTICATED, $session->user, $session->id, ['method' => $method]);

        return $session;
    }

    public function revoke(AuthSession $session, string $reason = 'logout'): AuthSession
    {
        if ($session->isRevoked()) {
            return $session;
        }

        $session->forceFill(['revoked_at' => now(), 'revoked_reason' => $reason])->save();
        $session->refreshTokens()->update(['revoked' => true]);

        SessionRevoked::dispatch($session, $reason);
        $this->audit->log(
            $reason === 'logout' ? AuditLogger::LOGOUT : AuditLogger::SESSION_REVOKED,
            $session->user,
            $session->id,
            ['reason' => $reason],
        );

        return $session;
    }

    /**
     * @return Collection<int, AuthSession>
     */
    public function activeFor(Authenticatable $user): Collection
    {
        return AuthSession::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->active()
            ->orderByDesc('last_seen_at')
            ->get()
            ->filter(fn (AuthSession $session) => ! $session->isExpired())
            ->values();
    }

    /**
     * Revoke every session of the user, except the given one.
     */
    public function revokeAll(Authenticatable $user, ?string $exceptId = null, string $reason = 'logout_global'): int
    {
        $count = 0;

        foreach ($this->activeFor($user) as $session) {
            if ($exceptId !== null && $session->id === $exceptId) {
                continue;
            }
            $this->revoke($session, $reason);
            $count++;
        }

        return $count;
    }

    /**
     * Logout of the current request: revoke the row and forget the link.
     */
    public function end(Request $request, string $reason = 'logout'): ?AuthSession
    {
        $session = $this->resolve($request);

        if ($session !== null) {
            $this->revoke($session, $reason);
        }

        $this->forget($request);

        return $session;
    }

    /**
     * Browser logins follow the per-user Laravel session lifetime when the
     * application defines one (users.session_normal / session_expiration).
     */
    public function idleMinutesFor(Authenticatable $user, bool $remember): ?int
    {
        if (config('supabase-auth.sessions.idle_from_user_lifetime', true)) {
            $column = $remember ? 'session_expiration' : 'session_normal';
            $value = $user->{$column} ?? null;

            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return $this->defaultIdleMinutes();
    }

    public function defaultIdleMinutes(): ?int
    {
        $idle = config('supabase-auth.sessions.idle_timeout_minutes');

        return $idle !== null && (int) $idle > 0 ? (int) $idle : null;
    }
}
