<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

/**
 * Socialite skeleton (Supabase: /auth/v1/authorize?provider=github and
 * /auth/v1/callback). Only providers listed in `supabase-auth.external.providers`
 * with credentials in config/services.php are exposed, and only when
 * laravel/socialite is installed; the user linking step is left to the
 * application through the `supabase-auth.external.resolver` binding
 * (see README "Prochaines étapes").
 */
class ExternalProviderController extends Controller
{
    private const STATE_PREFIX = 'supabase-auth:oauth-state:';

    private const STATE_COOKIE = 'oauth_state';

    public function authorize(Request $request): JsonResponse|RedirectResponse
    {
        $provider = (string) $request->query('provider', '');

        if (! $this->available($provider)) {
            return $this->error("Provider `{$provider}` is not enabled.", 'provider_disabled', 404);
        }

        // The API is stateless (no session to hold Socialite's own state), so
        // the anti-forgery `state` is kept server side for a few minutes and
        // must come back, once, with the callback.
        $state = Str::random(40);
        Cache::put(self::STATE_PREFIX.$state, $provider, now()->addMinutes(10));

        $redirect = Socialite::driver($provider)
            ->stateless()
            ->with(['state' => $state])
            ->redirect();

        $response = $request->wantsJson()
            ? response()->json(['url' => $redirect->getTargetUrl(), 'provider' => $provider])
            : $redirect;

        // The state is also bound to the browser that started the sign-in: a
        // link carrying somebody else's state is refused (login CSRF).
        return $response->withCookie(cookie(
            self::STATE_COOKIE, $state, 10, '/', null, $request->isSecure(), true, false, 'lax',
        ));
    }

    public function callback(Request $request, string $provider): JsonResponse
    {
        if (! $this->available($provider)) {
            return $this->error("Provider `{$provider}` is not enabled.", 'provider_disabled', 404);
        }

        if (! app()->bound('supabase-auth.external.resolver')) {
            return $this->error('No external identity resolver is bound.', 'not_implemented', 501);
        }

        $state = (string) $request->query('state', '');

        $bound = $request->cookie(self::STATE_COOKIE);

        if ($state === '' || ! is_string($bound) || ! hash_equals($bound, $state) || Cache::pull(self::STATE_PREFIX.$state) !== $provider) {
            return $this->error('The sign-in was not started here, or it expired.', 'invalid_state', 400);
        }

        $identity = Socialite::driver($provider)->stateless()->user();

        return app('supabase-auth.external.resolver')($provider, $identity, $request);
    }

    private function available(string $provider): bool
    {
        return $provider !== ''
            && class_exists(Socialite::class)
            && in_array($provider, (array) config('supabase-auth.external.providers', []), true)
            && config("services.{$provider}.client_id") !== null;
    }
}
