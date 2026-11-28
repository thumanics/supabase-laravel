<?php

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Events\CustomizingAccessToken;
use SupabaseLaravel\Auth\Events\RefreshTokenReuseDetected;
use SupabaseLaravel\Auth\Events\TokenIssued;
use SupabaseLaravel\Auth\Events\TokenRefreshed;
use SupabaseLaravel\Auth\Exceptions\InvalidRefreshToken;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\RefreshToken;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\UserRepresentation;

/**
 * Access tokens (short-lived ES256 JWT) and refresh tokens (opaque, stored
 * hashed, rotated on every use) for non-browser clients.
 *
 * Reuse detection follows Supabase: a refresh token already rotated is
 * accepted again inside `reuse_interval_seconds` (a client retrying a lost
 * response gets the same successor) and revokes the WHOLE session outside
 * it (a stolen token replayed later ends the legitimate client too).
 */
class TokenService
{
    public function __construct(
        private readonly Jwt $jwt,
        private readonly SessionManager $sessions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{access_token: string, token_type: string, expires_in: int, expires_at: int, refresh_token: string, user?: array<string, mixed>}
     */
    public function issue(AuthSession $session, Authenticatable $user): array
    {
        $refresh = $this->createRefreshToken($session, $user);
        $access = $this->accessToken($session, $user);

        TokenIssued::dispatch($session, $access['claims']);
        $this->audit->log(AuditLogger::TOKEN_ISSUED, $user, $session->id);

        return $this->response($access, $refresh['plain']);
    }

    /**
     * Rotate a refresh token: the presented token is consumed, a child token
     * and a new access token are returned.
     *
     * @return array{access_token: string, token_type: string, expires_in: int, expires_at: int, refresh_token: string, user?: array<string, mixed>}
     */
    public function refresh(string $plain): array
    {
        // The reuse handling writes (session revoked, audit) and then throws:
        // the exception is raised after the commit so those writes stay.
        $result = DB::transaction(function () use ($plain) {
            /** @var RefreshToken|null $token */
            $token = RefreshToken::query()
                ->where('token_hash', RefreshToken::hashOf($plain))
                ->lockForUpdate()
                ->first();

            if ($token === null) {
                throw InvalidRefreshToken::unknown();
            }

            $session = $token->session;
            $user = $session?->user;

            if ($session === null || $user === null) {
                throw InvalidRefreshToken::unknown();
            }

            // A banned account gets its dedicated refusal, before anything
            // is said about the session the ban revoked.
            if (AccountBan::isBanned($user)) {
                throw InvalidRefreshToken::banned(AccountBan::refusal($user));
            }

            // A blocked account (the application's `is_blocked` flag) must not
            // renew its access either: its refresh token is refused like an
            // unknown one, nothing is said about the account.
            if (! empty($user->is_blocked)) {
                throw InvalidRefreshToken::unknown();
            }

            if ($token->revoked) {
                return $this->handleReuse($token, $session, $user);
            }

            if (! $session->isUsable()) {
                $this->sessions->revoke($session, 'expired');

                return InvalidRefreshToken::sessionEnded();
            }

            if ($token->expires_at->isPast()) {
                throw InvalidRefreshToken::expired();
            }

            $child = $this->createRefreshToken($session, $user, $token);
            $token->forceFill([
                'revoked' => true,
                'used_at' => now(),
                'successor' => $child['plain'],
            ])->save();

            $this->sessions->touch($session);
            $access = $this->accessToken($session, $user);

            TokenRefreshed::dispatch($session);
            $this->audit->log(AuditLogger::TOKEN_REFRESHED, $user, $session->id);

            return $this->response($access, $child['plain'], $user);
        });

        if ($result instanceof InvalidRefreshToken) {
            throw $result;
        }

        return $result;
    }

    /**
     * A revoked token comes back: retry inside the grace window, theft
     * outside it.
     *
     * @return array{access_token: string, token_type: string, expires_in: int, expires_at: int, refresh_token: string, user?: array<string, mixed>}|InvalidRefreshToken
     */
    private function handleReuse(RefreshToken $token, AuthSession $session, Authenticatable $user): array|InvalidRefreshToken
    {
        if ($session->isRevoked()) {
            return InvalidRefreshToken::sessionEnded();
        }

        $grace = (int) config('supabase-auth.refresh.reuse_interval_seconds', 10);

        if ($token->successor !== null
            && $token->used_at !== null
            && $token->used_at->gt(now()->subSeconds($grace))
            && $session->isUsable()) {
            $access = $this->accessToken($session, $user);

            return $this->response($access, $token->successor, $user);
        }

        $this->sessions->revoke($session, 'refresh_token_reuse');
        RefreshTokenReuseDetected::dispatch($session);
        $this->audit->log(AuditLogger::TOKEN_REUSE_DETECTED, $user, $session->id, ['token_id' => $token->id]);

        return InvalidRefreshToken::reused();
    }

    /**
     * @return array{token: string, claims: array<string, mixed>}
     */
    public function accessToken(AuthSession $session, Authenticatable $user): array
    {
        $ttl = (int) config('supabase-auth.jwt.ttl_seconds', 3600);
        $now = now()->getTimestamp();

        $subject = config('supabase-auth.jwt.subject', 'id') === 'uuid' && isset($user->uuid)
            ? (string) $user->uuid
            : (string) $user->getAuthIdentifier();

        $claims = [
            'iss' => config('supabase-auth.jwt.issuer'),
            'aud' => config('supabase-auth.jwt.audience', 'authenticated'),
            'sub' => $subject,
            'role' => 'authenticated',
            'email' => $user->email ?? null,
            'phone' => (string) ($user->phone ?? ''),
            // Read by the row policies of a GoTrue project and by supabase-js;
            // a hook can neither change nor remove them (protected claims).
            'app_metadata' => UserRepresentation::appMetadata($user),
            'user_metadata' => (object) UserRepresentation::userMetadata($user),
            'is_anonymous' => UserRepresentation::isAnonymous($user),
            'session_id' => $session->id,
            'aal' => $session->aal,
            'amr' => UserRepresentation::amr($session),
            'iat' => $now,
            'exp' => $now + $ttl,
            'jti' => (string) Str::uuid(),
        ];

        $event = new CustomizingAccessToken($user, $session, $claims);
        event($event);

        // The project the token belongs to (several projects on one
        // installation): set after the hooks, which can never change it.
        $ref = config('supabase-auth.jwt.ref');
        if (is_string($ref) && $ref !== '') {
            $event->claims['ref'] = $ref;
        }

        return ['token' => $this->jwt->encode($event->claims), 'claims' => $event->claims];
    }

    /**
     * @return array{model: RefreshToken, plain: string}
     */
    private function createRefreshToken(AuthSession $session, Authenticatable $user, ?RefreshToken $parent = null): array
    {
        $plain = KeyManager::base64url(random_bytes(32));

        $model = RefreshToken::query()->create([
            'session_id' => $session->id,
            'user_id' => $user->getAuthIdentifier(),
            'token_hash' => RefreshToken::hashOf($plain),
            'parent_id' => $parent?->id,
            'expires_at' => now()->addMinutes((int) config('supabase-auth.refresh.ttl_minutes', 43200)),
        ]);

        return ['model' => $model, 'plain' => $plain];
    }

    /**
     * @param  array{token: string, claims: array<string, mixed>}  $access
     * @return array{access_token: string, token_type: string, expires_in: int, expires_at: int, refresh_token: string, user?: array<string, mixed>}
     */
    private function response(array $access, string $refresh, ?Authenticatable $user = null): array
    {
        $response = [
            'access_token' => $access['token'],
            'token_type' => 'bearer',
            'expires_in' => (int) $access['claims']['exp'] - now()->getTimestamp(),
            'expires_at' => (int) $access['claims']['exp'],
            'refresh_token' => $refresh,
        ];

        // The refresh grant answers the user too, as GoTrue does (supabase-js
        // rebuilds its session from this answer alone).
        return $user === null ? $response : $response + ['user' => UserRepresentation::of($user)];
    }
}
