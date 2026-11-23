<?php

declare(strict_types=1);

namespace App\Services\Tokens;

use App\Models\AccessToken;
use App\Models\OAuthAuthCode;
use App\Models\OAuthClient;
use App\Models\OAuthRefreshToken;
use App\Models\User;
use App\Notifications\UserSpecificNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use SupabaseLaravel\Rls\Facades\Rls;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Issues, finds and revokes the personal access tokens (`sl_pat_` + 40 random
 * characters). The token is returned once, at creation; only its SHA-256 is
 * stored (a 240-bit random secret needs no slow hash).
 */
class AccessTokens
{
    public const PREFIX = 'sl_pat_';

    /** OAuth access tokens (OAuth server): rows of the same table, kind 'oauth'. */
    public const OAUTH_PREFIX = 'sl_oat_';

    public static function looksLikeToken(?string $bearer): bool
    {
        return is_string($bearer) && (str_starts_with($bearer, self::PREFIX) || str_starts_with($bearer, self::OAUTH_PREFIX));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @param  list<string>  $scopes
     * @param  list<string>|null  $tables
     * @param  list<string>|null  $buckets
     * @param  list<string>|null  $ips  addresses or CIDR ranges
     * @return array{token: AccessToken, plain: string}
     */
    public function create(User $owner, string $name, array $scopes, Carbon $expiresAt, ?array $tables = null, ?array $buckets = null, ?array $ips = null): array
    {
        $plain = self::PREFIX.Str::random(40);

        $token = AccessToken::query()->create([
            'user_id' => $owner->getKey(),
            'kind' => 'personal',
            'name' => $name,
            'prefix' => substr($plain, 0, 12),
            'token_hash' => self::hash($plain),
            'scopes' => array_values(array_unique($scopes)),
            'tables' => $tables !== null && $tables !== [] ? $tables : null,
            'buckets' => $buckets !== null && $buckets !== [] ? $buckets : null,
            'ip_allowlist' => $ips !== null && $ips !== [] ? $ips : null,
            'expires_at' => $expiresAt,
        ]);

        return ['token' => $token, 'plain' => $plain];
    }

    /**
     * A short-lived OAuth access token (`sl_oat_…`) of a user for a client:
     * a row like any other, so every rule of the personal tokens applies.
     *
     * @param  list<string>  $scopes
     * @return array{token: AccessToken, plain: string}
     */
    public function createForOAuth(User $owner, OAuthClient $client, array $scopes, Carbon $expiresAt): array
    {
        $plain = self::OAUTH_PREFIX.Str::random(40);

        $token = AccessToken::query()->create([
            'user_id' => $owner->getKey(),
            'kind' => 'oauth',
            'oauth_client_id' => $client->getKey(),
            'name' => mb_substr($client->name, 0, 120),
            'prefix' => substr($plain, 0, 12),
            'token_hash' => self::hash($plain),
            'scopes' => array_values(array_unique($scopes)),
            'expires_at' => $expiresAt,
        ]);

        return ['token' => $token, 'plain' => $plain];
    }

    public function find(string $plain): ?AccessToken
    {
        return AccessToken::query()->where('token_hash', self::hash($plain))->first();
    }

    public function revoke(AccessToken $token, ?int $by = null): void
    {
        if ($token->isRevoked()) {
            return;
        }

        $token->forceFill(['revoked_at' => now(), 'revoked_by' => $by])->save();
    }

    /**
     * Revokes every token of the account still standing (password changed,
     * sessions or second factors reset by an administrator, account blocked or
     * banned, account deleted) and tells the owner once, in-app.
     *
     * @return int the number of tokens revoked
     */
    public function revokeAllFor(User $user, string $reason): int
    {
        $count = (int) Rls::asService(fn (): int => AccessToken::query()
            ->where('user_id', $user->getKey())
            ->whereNull('revoked_at')
            ->toBase()
            ->update(['revoked_at' => now(), 'revoked_reason' => $reason, 'updated_at' => now()]));

        // The refresh tokens of the OAuth applications go with the access
        // tokens, and so do the codes not exchanged yet.
        Rls::asService(fn (): int => OAuthRefreshToken::query()
            ->where('user_id', $user->getKey())
            ->whereNull('revoked_at')
            ->toBase()
            ->update(['revoked_at' => now(), 'updated_at' => now()]));
        Rls::asService(fn (): int => OAuthAuthCode::query()
            ->where('user_id', $user->getKey())
            ->whereNull('used_at')
            ->toBase()
            ->update(['used_at' => now()]));

        if ($count > 0) {
            $this->notifyRevoked($user, $count);
        }

        return $count;
    }

    public function activeCount(User $owner): int
    {
        return AccessToken::query()->where('user_id', $owner->getKey())->where('kind', 'personal')->whereNull('revoked_at')->where('expires_at', '>', now())->count();
    }

    public function ipAllowed(AccessToken $token, ?string $ip): bool
    {
        $list = $token->ip_allowlist;

        if ($list === null || $list === []) {
            return true;
        }

        return $ip !== null && IpUtils::checkIp($ip, $list);
    }

    private function notifyRevoked(User $owner, int $count): void
    {
        try {
            $owner->notify(new UserSpecificNotification($owner, [
                'notification_type' => 'access_tokens_revoked',
                'title' => __('vault.pat_revoked_title'),
                'message' => trans_choice('vault.pat_revoked', $count, ['count' => $count]),
            ]));
        } catch (Throwable) {
            // The tokens are revoked all the same.
        }
    }

    /**
     * The creation notice (in-app) sent to the owner; a failure never blocks.
     */
    public function notifyCreated(User $owner, AccessToken $token): void
    {
        try {
            $owner->notify(new UserSpecificNotification($owner, [
                'notification_type' => 'access_token_created',
                'title' => __('vault.pat_created_title'),
                'message' => __('vault.pat_created', ['name' => $token->name]),
            ]));
        } catch (Throwable) {
            // The log of the activity remains.
        }
    }
}
