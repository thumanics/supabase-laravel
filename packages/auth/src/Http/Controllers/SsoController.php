<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use SupabaseLaravel\Auth\Exceptions\SsoException;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\FlowState;
use SupabaseLaravel\Auth\Models\SsoProvider;
use SupabaseLaravel\Auth\Services\AuditLogger;
use SupabaseLaravel\Auth\Services\KeyManager;
use SupabaseLaravel\Auth\Services\PkceService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Services\Sso\OidcClient;
use SupabaseLaravel\Auth\Services\Sso\SamlClient;
use SupabaseLaravel\Auth\Services\Sso\SsoService;
use SupabaseLaravel\Auth\Services\TokenService;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\Users;

/**
 * Enterprise single sign-on (Supabase: signInWithSSO).
 *
 * - GET  /auth/v1/sso/providers                     the providers the login page shows a button for
 * - POST /auth/v1/sso {domain | email | provider_id, redirect_to?}   {url, provider}: where to send the browser
 * - GET  /auth/v1/sso/callback                      OpenID Connect: the provider sends the browser back here
 * - POST /auth/v1/sso/saml/acs/{provider}           SAML: the provider posts its answer here
 * - GET  /auth/v1/sso/saml/metadata/{provider}      SAML: metadata of this service provider
 * - POST /auth/v1/sso/exchange {code}               opens the session, like the magic link
 *
 * The provider never sends the browser back with a session: the callback
 * redirects to the front end with a single-use `code` (or an `error`), and
 * the front end trades it for the session cookie or the tokens. Neither
 * ever travels in a URL. Off unless config supabase-auth.sso.enabled.
 *
 * PKCE: a start with `code_challenge` (supabase-js `flowType: 'pkce'`) gets
 * a `code` of its flow instead, traded with the verifier at POST
 * /auth/v1/token?grant_type=pkce.
 */
class SsoController extends Controller
{
    public function __construct(
        private readonly AuthFactory $auth,
        private readonly SsoService $sso,
        private readonly OidcClient $oidc,
        private readonly SamlClient $saml,
        private readonly SessionManager $sessions,
        private readonly TokenService $tokens,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $log,
        private readonly PkceService $pkce,
    ) {}

    /**
     * What the login page needs for its "Sign in with ..." buttons: the id
     * and the name of each enabled provider an administrator chose to show.
     * Nothing else of a provider is public. An empty list when the single
     * sign-on is off.
     */
    public function providers(): JsonResponse
    {
        $providers = ! $this->sso->enabled() ? [] : SsoProvider::query()
            ->where('enabled', true)
            ->oldest()
            ->get()
            ->filter(fn (SsoProvider $provider): bool => $provider->showOnLogin() && $this->supports($provider))
            ->map(fn (SsoProvider $provider): array => ['id' => $provider->id, 'type' => $provider->type, 'name' => $provider->name])
            ->values()
            ->all();

        return response()->json(['providers' => $providers]);
    }

    public function start(Request $request): JsonResponse
    {
        if (! $this->sso->enabled()) {
            return $this->disabled();
        }

        $input = $request->validate([
            'provider_id' => ['required_without_all:domain,email', 'nullable', 'string', 'max:64'],
            'domain' => ['required_without_all:provider_id,email', 'nullable', 'string', 'max:255'],
            'email' => ['required_without_all:provider_id,domain', 'nullable', 'string', 'max:255'],
            'redirect_to' => ['sometimes', 'nullable', 'string', 'max:2048'],
        ] + PkceService::rules());

        $redirectTo = $this->sso->redirectTarget($input['redirect_to'] ?? null);

        if ($redirectTo === null) {
            return $this->error('The redirect URL is not allowed.', 'invalid_redirect', 422);
        }

        $email = isset($input['email']) ? Str::lower(trim((string) $input['email'])) : null;
        $provider = $this->sso->find(
            $input['provider_id'] ?? null,
            $input['domain'] ?? ($email !== null && str_contains($email, '@') ? Str::afterLast($email, '@') : null),
        );

        // One answer for an unknown domain, a disabled provider and a
        // protocol whose library is missing.
        if ($provider === null || ! $this->supports($provider)) {
            return $this->error('No single sign-on provider serves this account.', 'sso_provider_not_found', 404);
        }

        // PKCE: the callback answers a code of the flow, traded with the
        // verifier at POST /auth/v1/token?grant_type=pkce.
        $challenge = $this->pkce->challenge($request);
        $flow = $challenge === null ? [] : [
            'flow_state_id' => $this->pkce->begin(null, FlowState::SSO, 'sso:'.$provider->id, $challenge, max(300, (int) config('supabase-auth.sso.state_ttl_seconds', 600)))->id,
        ];

        try {
            if ($provider->type === SsoProvider::TYPE_OIDC) {
                $nonce = KeyManager::base64url(random_bytes(32));
                $verifier = KeyManager::base64url(random_bytes(48));
                $started = $this->sso->begin($provider, $redirectTo, ['nonce' => $nonce, 'verifier' => $verifier] + $flow);
                $url = $this->oidc->authorizationUrl($provider, $started['state'], $nonce, $verifier, $email);
            } else {
                $started = $this->sso->begin($provider, $redirectTo, $flow);
                $authn = $this->saml->request($provider, $started['state']);
                $this->sso->amend($started['state'], ['request_id' => $authn['id']]);
                $url = $authn['url'];
            }
        } catch (SsoException $exception) {
            $this->failed($request, $provider->id, $exception);

            return $this->error('The identity provider cannot be reached. Try again later.', $exception->reason, 502);
        }

        return response()
            ->json(['url' => $url, 'provider' => ['id' => $provider->id, 'type' => $provider->type, 'name' => $provider->name]])
            ->withCookie(cookie(
                SsoService::COOKIE,
                $started['binding'],
                (int) ceil(max(60, (int) config('supabase-auth.sso.state_ttl_seconds', 600)) / 60),
                '/', null, $request->isSecure(), true, false, 'lax',
            ));
    }

    public function callback(Request $request): JsonResponse|RedirectResponse
    {
        if (! $this->sso->enabled()) {
            return $this->disabled();
        }

        $state = $request->query('state');
        $state = is_string($state) ? $state : '';
        $record = $this->sso->peek($state);

        // Opened in another browser, the state is refused and left to the
        // one that started the sign-in.
        if ($record === null || ! $this->sso->boundTo($record, $request->cookie(SsoService::COOKIE))) {
            return $this->invalidState($request);
        }

        $record = $this->sso->pull($state);
        $provider = $record === null ? null : $this->provider($record['provider_id'] ?? null, SsoProvider::TYPE_OIDC);

        if ($record === null || $provider === null || ! is_string($record['nonce'] ?? null) || ! is_string($record['verifier'] ?? null)) {
            return $this->invalidState($request);
        }

        try {
            $code = $request->query('code');

            if ($request->query('error') !== null || ! is_string($code) || $code === '') {
                $error = $request->query('error');

                throw new SsoException('provider_error', 'The identity provider refused the sign-in.', 400, is_string($error) ? mb_substr($error, 0, 200) : 'No authorization code.');
            }

            $who = $this->oidc->identity($provider, $code, $record['nonce'], $record['verifier']);
            $user = $this->sso->account($provider, $who['subject'], $who['email'], $who, $who['email_verified']);
        } catch (SsoException $exception) {
            return $this->refused($request, $record, $provider, $exception);
        }

        return $this->accepted($record, $provider, $user);
    }

    public function acs(Request $request, string $provider): JsonResponse|RedirectResponse
    {
        if (! $this->sso->enabled()) {
            return $this->disabled();
        }

        $relayState = $request->input('RelayState');
        $samlResponse = $request->input('SAMLResponse');

        // Only the answer to a request made here is taken: without a known
        // RelayState (a sign-in started at the provider) there is none.
        // This post comes from another site, so the browser cookie is not
        // sent with it: the browser is checked when the code is exchanged.
        $record = is_string($relayState) ? $this->sso->pull($relayState) : null;
        $model = $record === null ? null : $this->provider($record['provider_id'] ?? null, SsoProvider::TYPE_SAML);

        if ($record === null || $model === null || $model->id !== $provider || ! is_string($record['request_id'] ?? null) || ! $this->supports($model)) {
            return $this->invalidState($request, $provider);
        }

        try {
            if (! is_string($samlResponse) || $samlResponse === '') {
                throw new SsoException('invalid_saml_response', detail: 'No SAMLResponse.');
            }

            $who = $this->saml->identity($model, $samlResponse, $record['request_id']);
            $user = $this->sso->account($model, $who['subject'], $who['email'], $who);
        } catch (SsoException $exception) {
            return $this->refused($request, $record, $model, $exception);
        }

        return $this->accepted($record, $model, $user);
    }

    public function metadata(string $provider): JsonResponse|Response
    {
        if (! $this->sso->enabled()) {
            return $this->disabled();
        }

        // Served for a provider not enabled yet: the identity provider is
        // usually configured from this document before the first sign-in.
        $model = SsoProvider::query()->whereKey($provider)->where('type', SsoProvider::TYPE_SAML)->first();

        if ($model === null || ! SamlClient::available()) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        try {
            return response($this->saml->metadata($model), 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
        } catch (SsoException $exception) {
            $this->log->warning('supabase-auth: SAML metadata could not be built', ['provider_id' => $model->id, 'detail' => $exception->detail]);

            return $this->error('The provider is not configured correctly.', $exception->reason, 500);
        }
    }

    public function exchange(Request $request): JsonResponse
    {
        if (! $this->sso->enabled()) {
            return $this->disabled();
        }

        $code = (string) $request->validate(['code' => ['required', 'string', 'max:128']])['code'];
        $grant = $this->sso->redeem($code, $request->cookie(SsoService::COOKIE));
        $user = $grant === null ? null : Users::provider()->retrieveById($grant['user_id']);

        if ($grant === null || $user === null) {
            return $this->error('The sign-in code is invalid or expired.', 'invalid_code', 401);
        }
        // Checked again: the account may have been blocked since the callback.
        if (! empty($user->is_blocked)) {
            return $this->error(__('auth.login_failed'), 'user_blocked', 403);
        }
        if (AccountBan::isBanned($user)) {
            return $this->banned($user);
        }

        $this->audit->log(AuditLogger::SSO_SIGNED_IN, $user, null, ['provider_id' => $grant['provider_id']], $request);
        $forget = cookie()->forget(SsoService::COOKIE);

        if ($request->hasSession()) {
            $request->session()->regenerate();

            foreach ((array) config('sanctum.guard', []) as $name) {
                $guard = $this->auth->guard($name);
                if ($guard instanceof SessionGuard) {
                    // Fires Login: the browser row is opened by StartSessionOnLogin.
                    $guard->login($user);
                    break;
                }
            }

            return response()->json(['message' => __('auth.login_success'), 'aal' => AuthSession::AAL1, 'user' => $this->userPayload($user)])->withCookie($forget);
        }

        $session = $this->sessions->start($request, $user, ['kind' => AuthSession::KIND_TOKEN, 'method' => 'sso']);

        return response()->json($this->tokens->issue($session, $user) + ['aal' => $session->aal, 'user' => $this->userPayload($user)])->withCookie($forget);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function accepted(array $record, SsoProvider $provider, Authenticatable $user): RedirectResponse
    {
        if (isset($record['flow_state_id'])) {
            $flow = $this->pkce->find(is_string($record['flow_state_id']) ? $record['flow_state_id'] : null);
            $code = $flow === null ? null : $this->pkce->issueAuthCode($flow, $user);

            return $code === null
                ? $this->back((string) $record['redirect_to'], ['error' => 'flow_state_expired', 'error_description' => 'invalid flow state, flow state has expired'])
                : $this->back((string) $record['redirect_to'], ['code' => $code]);
        }

        $code = $this->sso->issueCode($user, $provider, (string) ($record['binding'] ?? ''));

        return $this->back((string) $record['redirect_to'], ['code' => $code]);
    }

    /**
     * The sign-in was started here but cannot be completed: the browser
     * goes back to the front end with the reason, never with what the
     * provider sent.
     *
     * @param  array<string, mixed>  $record
     */
    private function refused(Request $request, array $record, SsoProvider $provider, SsoException $exception): RedirectResponse
    {
        $this->failed($request, $provider->id, $exception);

        return $this->back((string) $record['redirect_to'], ['error' => $exception->reason, 'error_description' => $exception->getMessage()]);
    }

    private function invalidState(Request $request, ?string $providerId = null): JsonResponse
    {
        $this->audit->log(AuditLogger::SSO_FAILED, null, null, array_filter(['provider_id' => $providerId, 'reason' => 'invalid_state']), $request);

        return $this->error('The sign-in was not started here, or it expired.', 'invalid_state', 400);
    }

    private function failed(Request $request, string $providerId, SsoException $exception): void
    {
        $this->audit->log(AuditLogger::SSO_FAILED, null, null, ['provider_id' => $providerId, 'reason' => $exception->reason], $request);
        $this->log->warning('supabase-auth: single sign-on failed', ['provider_id' => $providerId, 'reason' => $exception->reason, 'detail' => $exception->detail]);
    }

    /**
     * 303: the assertion consumer is reached by POST, the front end by GET.
     *
     * @param  array<string, string>  $query
     */
    private function back(string $redirectTo, array $query): RedirectResponse
    {
        return redirect()->away($redirectTo.(str_contains($redirectTo, '?') ? '&' : '?').http_build_query($query), 303);
    }

    private function provider(mixed $id, string $type): ?SsoProvider
    {
        $provider = is_string($id) ? $this->sso->find($id, null) : null;

        return $provider !== null && $provider->type === $type ? $provider : null;
    }

    private function supports(SsoProvider $provider): bool
    {
        return match ($provider->type) {
            SsoProvider::TYPE_OIDC => OidcClient::available(),
            SsoProvider::TYPE_SAML => SamlClient::available(),
            default => false,
        };
    }

    private function disabled(): JsonResponse
    {
        return $this->error('Single sign-on is disabled.', 'disabled', 404);
    }
}
