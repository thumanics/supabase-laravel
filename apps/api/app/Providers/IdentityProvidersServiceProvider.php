<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\ThirdPartyAuth\ThirdPartyTokens;
use App\Services\ThirdPartyAuth\VaultSecretStore;
use App\Services\Tokens\AccessTokens;
use Illuminate\Auth\RequestGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;
use SupabaseLaravel\Auth\Contracts\SecretStore;

/**
 * Studio > Fournisseurs d'identité.
 *
 * - The client secret of an OpenID Connect provider (packages/auth) is kept
 *   in the vault of the application.
 * - Third-party authentication: the `third-party-jwt` guard joins the guard
 *   list of Sanctum, last. It only ever answers on the surfaces of config
 *   third-party-auth.surfaces, for what the issuer of the token was opened
 *   to (ThirdPartyTokens::opened): on every other route a third-party token
 *   authenticates nobody.
 */
class IdentityProvidersServiceProvider extends ServiceProvider
{
    public const GUARD = 'third-party-jwt';

    public function register(): void
    {
        $this->app->singleton(ThirdPartyTokens::class);
        $this->app->bind(SecretStore::class, VaultSecretStore::class);

        // Once every provider has registered its own guards: this one is the last tried.
        $this->app->booted(function (Application $app): void {
            $config = $app['config'];

            $config->set('auth.guards.'.self::GUARD, ['driver' => self::GUARD, 'provider' => $config->get('auth.defaults.provider', 'users')]);

            $guards = (array) $config->get('sanctum.guard', ['web']);

            if (! in_array(self::GUARD, $guards, true)) {
                $guards[] = self::GUARD;
                $config->set('sanctum.guard', $guards);
            }
        });

        Auth::extend(self::GUARD, function (Application $app, string $name, array $config) {
            $provider = $app[AuthFactory::class]->createUserProvider($config['provider'] ?? null);

            return tap(new RequestGuard(
                function (Request $request) use ($app): ?Authenticatable {
                    $bearer = $request->bearerToken();
                    $tokens = $app->make(ThirdPartyTokens::class);

                    if (! is_string($bearer) || $bearer === '' || AccessTokens::looksLikeToken($bearer) || ! $tokens->accepts($request)) {
                        return null;
                    }

                    return $tokens->resolve($bearer, $request);
                },
                $app['request'],
                $provider,
            ), fn ($guard) => $app->refresh('request', $guard, 'setRequest'));
        });
    }
}
