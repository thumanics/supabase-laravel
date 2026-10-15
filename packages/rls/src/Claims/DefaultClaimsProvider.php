<?php

namespace SupabaseLaravel\Rls\Claims;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use SupabaseLaravel\Rls\Contracts\ClaimsProvider;

/**
 * Builds Supabase-shaped claims from the authenticated user.
 *
 * `sub` is always a string (JWT convention); auth.uid() casts it in SQL.
 * `app_metadata.roles` / `app_metadata.permissions` come from spatie/permission
 * when the user model uses HasRoles / HasPermissions. `session_id` and `aal`
 * are read from the request attributes posted by the auth package.
 */
class DefaultClaimsProvider implements ClaimsProvider
{
    /** @var list<Closure(array<string, mixed>, ?Authenticatable, ?Request): array<string, mixed>> */
    protected static array $extensions = [];

    public function __construct(protected Repository $config) {}

    /**
     * Register a callback that may add or alter claims (e.g. tenant_id).
     *
     * @param  Closure(array<string, mixed>, ?Authenticatable, ?Request): array<string, mixed>  $callback
     */
    public static function extend(Closure $callback): void
    {
        static::$extensions[] = $callback;
    }

    public static function flushExtensions(): void
    {
        static::$extensions = [];
    }

    public function forUser(Authenticatable $user, ?Request $request = null): array
    {
        $claims = $this->base($this->roleName('authenticated'), $request) + [
            'sub' => (string) $user->getAuthIdentifier(),
            'email' => $this->attribute($user, 'email'),
            'is_anonymous' => (bool) $this->attribute($user, 'is_anonymous', false),
            'app_metadata' => [
                'provider' => 'email',
                'roles' => $this->spatieRoles($user),
                'permissions' => $this->spatiePermissions($user),
            ],
            'user_metadata' => [],
        ];

        return $this->applyExtensions($claims, $user, $request);
    }

    public function forAnonymous(?Request $request = null): array
    {
        return $this->applyExtensions($this->base($this->roleName('anon'), $request), null, $request);
    }

    public function forService(): array
    {
        return $this->applyExtensions($this->base($this->roleName('service'), null), null, null);
    }

    /**
     * @return array<string, mixed>
     */
    protected function base(string $role, ?Request $request): array
    {
        $claims = [
            'iss' => (string) $this->config->get('rls.claims.issuer', 'laravel'),
            'role' => $role,
            'aal' => 'aal1',
            'iat' => time(),
        ];

        if ($request !== null) {
            $sessionId = $request->attributes->get($this->config->get('rls.claims.session_attribute', 'auth.session_id'));
            $aal = $request->attributes->get($this->config->get('rls.claims.aal_attribute', 'auth.aal'));

            if (is_string($sessionId) && $sessionId !== '') {
                $claims['session_id'] = $sessionId;
            }

            if (in_array($aal, ['aal1', 'aal2'], true)) {
                $claims['aal'] = $aal;
            }
        }

        return $claims;
    }

    /**
     * @return list<string>
     */
    protected function spatieRoles(Authenticatable $user): array
    {
        if (! $this->config->get('rls.claims.spatie', true) || ! method_exists($user, 'getRoleNames')) {
            return [];
        }

        return array_values(array_map('strval', $user->getRoleNames()->all()));
    }

    /**
     * @return list<string>
     */
    protected function spatiePermissions(Authenticatable $user): array
    {
        if (! $this->config->get('rls.claims.spatie', true) || ! method_exists($user, 'getAllPermissions')) {
            return [];
        }

        $names = $user->getAllPermissions()->pluck('name')->map(fn ($name) => (string) $name)->unique()->values();

        return $names->all();
    }

    protected function attribute(Authenticatable $user, string $key, mixed $default = null): mixed
    {
        if (method_exists($user, 'getAttribute')) {
            return $user->getAttribute($key) ?? $default;
        }

        return $user->{$key} ?? $default;
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return array<string, mixed>
     */
    protected function applyExtensions(array $claims, ?Authenticatable $user, ?Request $request): array
    {
        foreach (static::$extensions as $extension) {
            $claims = $extension($claims, $user, $request);
        }

        return $claims;
    }

    protected function roleName(string $key): string
    {
        return (string) $this->config->get("rls.roles.{$key}", $key === 'service' ? 'service_role' : $key);
    }
}
