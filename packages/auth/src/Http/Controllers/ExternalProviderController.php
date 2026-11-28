<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\FlowState;
use SupabaseLaravel\Auth\Services\PkceService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Services\TokenService;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\RedirectTarget;
use Symfony\Component\HttpFoundation\Response;

/**
 * Socialite skeleton (Supabase: /auth/v1/authorize?provider=github and
 * /auth/v1/callback). Only providers listed in `supabase-auth.external.providers`
 * with credentials in config/services.php are exposed, and only when
 * laravel/socialite is installed; the user linking step is left to the
 * application through the `supabase-auth.external.resolver` binding
 * (see README "Prochaines étapes").
 *
 * The resolver answers the callback itself, or returns the account it
 * resolved: the browser is then sent to `redirect_to` (allow-listed, else
 * `external.redirect`) as GoTrue does, with `?code=` when /authorize was
 * called with a `code_challenge` (PKCE), else with the tokens in the
 * fragment.
 */
class ExternalProviderController extends Controller
{
    private const STATE_PREFIX = 'supabase-auth:oauth-state:';

    /** What the callback needs besides the provider: `redirect_to`, the PKCE flow. */
    private const CONTEXT_SUFFIX = ':context';

    private const STATE_COOKIE = 'oauth_state';

    public function __construct(
        private readonly PkceService $pkce,
        private readonly SessionManager $sessions,
        private readonly TokenService $tokens,
    ) {}

    public function authorize(Request $request): JsonResponse|RedirectResponse
    {
        $provider = (string) $request->query('provider', '');

        if (! $this->available($provider)) {
            return $this->error("Provider `{$provider}` is not enabled.", 'provider_disabled', 404);
        }

        $request->validate(PkceService::rules() + ['redirect_to' => ['sometimes', 'nullable', 'string', 'max:2048']]);

        // The API is stateless (no session to hold Socialite's own state), so
        // the anti-forgery `state` is kept server side for a few minutes and
        // must come back, once, with the callback.
        $state = Str::random(40);
        Cache::put(self::STATE_PREFIX.$state, $provider, now()->addMinutes(10));

        $challenge = $this->pkce->challenge($request);
        Cache::put(self::STATE_PREFIX.$state.self::CONTEXT_SUFFIX, [
            'redirect_to' => RedirectTarget::resolve($request->input('redirect_to'), (string) config('supabase-auth.external.redirect')),
            'flow_state_id' => $challenge === null ? null : $this->pkce->begin(null, FlowState::OAUTH, $provider, $challenge, 600)->id,
        ], now()->addMinutes(10));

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

    public function callback(Request $request, string $provider): Response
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

        $context = Cache::pull(self::STATE_PREFIX.$state.self::CONTEXT_SUFFIX);
        $context = is_array($context) ? $context : [];

        $identity = Socialite::driver($provider)->stateless()->user();

        $resolved = app('supabase-auth.external.resolver')($provider, $identity, $request);

        if ($resolved instanceof Authenticatable) {
            return $this->signedIn($request, $resolved, $context);
        }

        return $resolved instanceof Response ? $resolved : response($resolved);
    }

    /**
     * The resolver returned the account: back to the front end with the
     * code of the PKCE flow, or with the tokens in the fragment.
     *
     * @param  array<array-key, mixed>  $context
     */
    private function signedIn(Request $request, Authenticatable $user, array $context): RedirectResponse
    {
        $redirectTo = is_string($context['redirect_to'] ?? null) ? $context['redirect_to'] : (string) config('supabase-auth.external.redirect');
        $flowId = is_string($context['flow_state_id'] ?? null) ? $context['flow_state_id'] : null;

        if (! empty($user->is_blocked) || AccountBan::isBanned($user)) {
            return $this->refused($redirectTo, 'user_banned', 'User is banned');
        }

        if ($flowId !== null) {
            $flow = $this->pkce->find($flowId);
            $code = $flow === null ? null : $this->pkce->issueAuthCode($flow, $user);

            return $code === null
                ? $this->refused($redirectTo, 'flow_state_expired', 'invalid flow state, flow state has expired')
                : redirect()->away(RedirectTarget::withQuery($redirectTo, ['code' => $code]), 303);
        }

        $session = $this->sessions->start($request, $user, ['kind' => AuthSession::KIND_TOKEN, 'method' => FlowState::OAUTH]);
        $tokens = $this->tokens->issue($session, $user);

        return redirect()->away(RedirectTarget::withFragment($redirectTo, [
            'access_token' => $tokens['access_token'],
            'expires_at' => $tokens['expires_at'],
            'expires_in' => $tokens['expires_in'],
            'refresh_token' => $tokens['refresh_token'],
            'token_type' => $tokens['token_type'],
        ]), 303);
    }

    private function refused(string $redirectTo, string $errorCode, string $description): RedirectResponse
    {
        $params = ['error' => 'access_denied', 'error_code' => $errorCode, 'error_description' => $description];

        return redirect()->away(RedirectTarget::withFragment(RedirectTarget::withQuery($redirectTo, $params), $params), 303);
    }

    private function available(string $provider): bool
    {
        return $provider !== ''
            && class_exists(Socialite::class)
            && in_array($provider, (array) config('supabase-auth.external.providers', []), true)
            && config("services.{$provider}.client_id") !== null;
    }
}
