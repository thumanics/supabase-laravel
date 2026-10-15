<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
    public function authorize(Request $request): JsonResponse|RedirectResponse
    {
        $provider = (string) $request->query('provider', '');

        if (! $this->available($provider)) {
            return $this->error("Provider `{$provider}` is not enabled.", 'provider_disabled', 404);
        }

        $redirect = Socialite::driver($provider)
            ->stateless()
            ->redirect();

        return $request->wantsJson()
            ? response()->json(['url' => $redirect->getTargetUrl(), 'provider' => $provider])
            : $redirect;
    }

    public function callback(Request $request, string $provider): JsonResponse
    {
        if (! $this->available($provider)) {
            return $this->error("Provider `{$provider}` is not enabled.", 'provider_disabled', 404);
        }

        if (! app()->bound('supabase-auth.external.resolver')) {
            return $this->error('No external identity resolver is bound.', 'not_implemented', 501);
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
