<?php

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use SupabaseLaravel\Auth\Events\MagicLinkRequested;
use SupabaseLaravel\Auth\Models\FlowState;
use SupabaseLaravel\Auth\Models\OneTimeToken;
use SupabaseLaravel\Auth\Notifications\MagicLinkNotification;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\RedirectTarget;
use SupabaseLaravel\Auth\Support\Users;

/**
 * Passwordless sign-in: a single-use token (stored hashed) e-mailed to a
 * known address. Unknown addresses are silently ignored by the caller so
 * the endpoint never reveals whether an account exists.
 */
class MagicLinkService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PkceService $pkce,
    ) {}

    /**
     * `$challenge` (PKCE): the link opens GET /auth/v1/verify, which sends
     * the browser to `$redirectTo` with `?code=` (GoTrue verifyGet). Without
     * one, the link opens the front-end page of `magic_link.redirect`, which
     * calls POST /auth/v1/verify.
     *
     * @param  array{challenge: string, method: string}|null  $challenge
     */
    public function send(string $email, ?array $challenge = null, ?string $redirectTo = null): void
    {
        $user = Users::provider()->retrieveByCredentials(['email' => $email]);

        if ($user === null || ! empty($user->is_blocked) || AccountBan::isBanned($user)) {
            return;
        }

        $ttl = (int) config('supabase-auth.magic_link.ttl_minutes', 15);
        $plain = KeyManager::base64url(random_bytes(32));

        OneTimeToken::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('type', OneTimeToken::MAGIC_LINK)
            ->whereNull('used_at')
            ->delete();

        OneTimeToken::query()->create([
            'user_id' => $user->getAuthIdentifier(),
            'type' => OneTimeToken::MAGIC_LINK,
            'token_hash' => hash('sha256', $plain),
            'relates_to' => $email,
            'expires_at' => now()->addMinutes($ttl),
        ]);

        if ($challenge === null) {
            $this->pkce->forget($user, FlowState::MAGIC_LINK);

            $url = (string) config('supabase-auth.magic_link.redirect').'?'.http_build_query([
                'token' => $plain,
                'type' => OneTimeToken::MAGIC_LINK,
                'email' => $email,
            ]);
        } else {
            $this->pkce->begin($user, FlowState::MAGIC_LINK, 'email', $challenge, $ttl * 60);

            $url = self::verifyEndpoint().'?'.http_build_query([
                'token' => $plain,
                'type' => OneTimeToken::MAGIC_LINK,
                'redirect_to' => RedirectTarget::resolve($redirectTo, (string) config('supabase-auth.magic_link.redirect')),
            ]);
        }

        MagicLinkRequested::dispatch($user, $url);

        if (method_exists($user, 'notify')) {
            $user->notify(new MagicLinkNotification($url, $ttl));
        }

        $this->audit->log(AuditLogger::MAGIC_LINK_SENT, $user);
    }

    /**
     * Public URL of GET /auth/v1/verify, built from the configuration (never
     * from the Host header of the request).
     */
    public static function verifyEndpoint(): string
    {
        $base = rtrim((string) config('app.url'), '/');
        $prefix = trim((string) config('supabase-auth.routes.prefix', 'auth/v1'), '/');

        return $base.'/'.$prefix.'/verify';
    }

    /**
     * The user a still usable token belongs to, without spending it: lets
     * the caller refuse an account (blocked, banned) and keep its link.
     */
    public function peek(string $plain, ?string $email, string $type = OneTimeToken::MAGIC_LINK): ?Authenticatable
    {
        $token = $this->usableToken($plain, $email, $type);

        return $token === null ? null : Users::provider()->retrieveById($token->user_id);
    }

    /**
     * Consume the token of the given type (magic link or invitation): the
     * user it belongs to, or null. A token is spent by its first use.
     */
    public function consume(string $plain, ?string $email, string $type = OneTimeToken::MAGIC_LINK): ?Authenticatable
    {
        $token = $this->usableToken($plain, $email, $type);

        if ($token === null) {
            return null;
        }

        // Atomic: of two simultaneous requests with the same link, one wins.
        $spent = OneTimeToken::query()
            ->whereKey($token->getKey())
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        if ($spent !== 1) {
            return null;
        }

        $user = Users::provider()->retrieveById($token->user_id);

        if ($user === null) {
            return null;
        }

        if ($type === OneTimeToken::MAGIC_LINK) {
            $this->audit->log(AuditLogger::MAGIC_LINK_USED, $user);
        }

        return $user;
    }

    /**
     * `$email` null: the link alone identifies the token (supabase-js
     * `verifyOtp({ token_hash, type })`); 256 random bits, looked up by hash.
     */
    private function usableToken(string $plain, ?string $email, string $type): ?OneTimeToken
    {
        $token = OneTimeToken::query()
            ->where('token_hash', hash('sha256', $plain))
            ->where('type', $type)
            ->first();

        if ($token === null || ! $token->isUsable()) {
            return null;
        }

        if ($email !== null && strcasecmp((string) $token->relates_to, $email) !== 0) {
            return null;
        }

        return $token;
    }
}
