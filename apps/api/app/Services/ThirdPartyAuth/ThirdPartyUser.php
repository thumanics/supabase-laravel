<?php

declare(strict_types=1);

namespace App\Services\ThirdPartyAuth;

use App\Models\ThirdPartyIssuer;
use App\Models\User;
use LogicException;
use SupabaseLaravel\Auth\Contracts\ExternalPrincipal;

/**
 * The caller of a request that carries a token of a trusted third-party
 * issuer (Firebase, Auth0, Clerk, Cognito...). It is not an account: nothing
 * of it is in the `users` table and it can never be saved.
 *
 * It is a User so that the gates written for accounts (policies, middleware)
 * take it, but one without any role or permission of the application: what
 * it may read or write is decided by the row policies of PostgreSQL, which
 * receive its claims (ThirdPartyClaims). Its identifier is the subject of
 * the token prefixed with the issuer, so it can never be taken for the id of
 * an account, here or in `auth.uid()`.
 */
class ThirdPartyUser extends User implements ExternalPrincipal
{
    protected $table = 'users';

    private string $principal = '';

    private ?ThirdPartyIssuer $issuer = null;

    /** @var array<string, mixed> */
    private array $tokenClaims = [];

    /**
     * @param  array<string, mixed>  $claims  the verified claims of the token
     */
    public static function fromToken(ThirdPartyIssuer $issuer, string $subject, ?string $email, array $claims): self
    {
        $user = new self;
        $user->issuer = $issuer;
        $user->tokenClaims = $claims;
        $user->principal = self::principalOf($issuer, $subject);

        $user->setRawAttributes([
            'email' => $email,
            // The issuer vouches for its own subjects: the `verified` gate is
            // about accounts of this application.
            'email_verified_at' => now(),
            'is_blocked' => false,
        ], true);
        // No role, no permission: never looked up, never granted.
        $user->setRelation('roles', $user->newCollection());
        $user->setRelation('permissions', $user->newCollection());

        return $user;
    }

    /**
     * `{issuer id}:{subject}`: unique across issuers, and never a number.
     */
    public static function principalOf(ThirdPartyIssuer $issuer, string $subject): string
    {
        return $issuer->id.':'.$subject;
    }

    public function issuer(): ThirdPartyIssuer
    {
        return $this->issuer ?? throw new LogicException('A third-party principal always has an issuer.');
    }

    /**
     * @return array<string, mixed>
     */
    public function tokenClaims(): array
    {
        return $this->tokenClaims;
    }

    public function subject(): string
    {
        return substr($this->principal, strlen($this->issuer()->id) + 1);
    }

    public function getAuthIdentifier(): string
    {
        return $this->principal;
    }

    public function getOtpEnabledAttribute(): bool
    {
        return false;
    }

    public function isBlocked(): bool
    {
        return false;
    }

    public function hasRole($roles, ?string $guard = null): bool
    {
        return false;
    }

    public function hasAnyRole(...$roles): bool
    {
        return false;
    }

    public function hasAllRoles($roles, ?string $guard = null): bool
    {
        return false;
    }

    public function hasPermissionTo($permission, $guardName = null): bool
    {
        return false;
    }

    public function checkPermissionTo($permission, $guardName = null): bool
    {
        return false;
    }

    public function hasDirectPermission($permission): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        throw new LogicException('A third-party principal is not an account and cannot be saved.');
    }
}
