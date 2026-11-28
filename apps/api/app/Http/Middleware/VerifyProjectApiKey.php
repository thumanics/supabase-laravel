<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Platform\ProjectApiKey;
use App\Platform\ProjectApiKeys;
use App\Projects\ProjectContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use SupabaseLaravel\Rls\Http\Middleware\ApplyRowLevelSecurity;
use Symfony\Component\HttpFoundation\Response;

/**
 * API keys of the projects (registry mode), after ResolveProject and
 * HandleCors: a request that presents a project key (`apikey` header, or
 * `Authorization: Bearer sl_pk_…` / `sl_sk_…`) is only served when the key is
 * a live key of the project of the host. The key of another project, a
 * revoked or an expired one is a 401, whatever else the request carries.
 *
 * The kind of the key picks the database role, as Supabase does: a secret
 * key without user credentials (no Authorization, or the key itself as the
 * bearer) runs the data paths as `service_role` (the `rls` middleware reads
 * ApplyRowLevelSecurity::SERVICE_ATTRIBUTE), and bypasses RLS; a user token
 * next to it is still `authenticated`; a publishable key changes nothing
 * (`anon`, or `authenticated` with a user token). A secret key sent by a
 * browser (a Mozilla user agent, an Origin, Sec-Fetch-Site or Sec-Fetch-Dest header) is a
 * 401, like Supabase refuses its secret keys in browsers.
 *
 * A key is not required unless `projects.api_keys.required` (and even then
 * not on the /auth/v1 routes Supabase leaves open: links, redirects of the
 * identity providers, JWKS, health); it identifies the client, it is not a
 * user. A service request only passes the user gates on the data paths and
 * the administration of the accounts (App\Projects\ServiceRoleRoutes).
 * Single mode: does nothing, reads nothing.
 */
class VerifyProjectApiKey
{
    /** The verified key of the request (an App\Models\Platform\ProjectApiKey). */
    public const ATTRIBUTE = 'project.api_key';

    /**
     * Headers only a browser sends (forbidden header names for page scripts,
     * or set by the browser). Not Sec-Fetch-Mode: Node's fetch (undici) sends
     * `Sec-Fetch-Mode: cors` from a server, and a browser always adds
     * Sec-Fetch-Site (and Origin on a cross-origin call) next to it.
     */
    private const BROWSER_HEADERS = ['Origin', 'Sec-Fetch-Site', 'Sec-Fetch-Dest'];

    /**
     * GET /auth/v1/… served without a key when keys are required (Supabase's
     * Kong: verify, callback, authorize, health, .well-known/jwks.json; plus
     * the single sign-on callback and SAML metadata, reached from the
     * identity provider). `settings` keeps needing the key, as in Supabase.
     */
    private const OPEN_GET_ROUTES = ['verify', 'authorize', 'callback', 'callback/*', 'sso/callback', 'sso/saml/metadata/*', '.well-known/jwks.json', 'health'];

    /** POST /auth/v1/… without a key: the SAML assertion the identity provider has the browser post. */
    private const OPEN_POST_ROUTES = ['sso/saml/acs/*'];

    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectApiKeys $keys,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->context->isRegistry()
            || $this->context->depth() === 0
            || $request->attributes->get(ResolveProject::CONSOLE) === true) {
            return $next($request);
        }

        $presented = $this->presented($request);

        if ($presented === null) {
            return config('projects.api_keys.required') === true && ! $request->isMethod('OPTIONS') && ! $this->openWithoutKey($request)
                ? $this->refuse('api_key_required')
                : $next($request);
        }

        $key = $this->keys->verify($presented, $this->context->current());

        if ($key === null) {
            // Only failures count against an address, as for the platform keys.
            $failures = 'project-api-key-failures|'.$request->ip();

            if (RateLimiter::tooManyAttempts($failures, max(1, (int) config('projects.api_failure_limit', 30)))) {
                return response()->json(['message' => __('projects.invalid_api_key'), 'code' => 'too_many_attempts'], 429, [
                    'Retry-After' => (string) RateLimiter::availableIn($failures),
                ]);
            }

            RateLimiter::hit($failures, 60);

            return $this->refuse('invalid_api_key');
        }

        if ($key->kind === ProjectApiKey::SECRET && $this->fromBrowser($request)) {
            return $this->refuse('secret_key_in_browser');
        }

        // At most one write per minute and key.
        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set(self::ATTRIBUTE, $key);

        if ($key->kind === ProjectApiKey::SECRET && $this->withoutUserCredentials($request)) {
            $request->attributes->set(ApplyRowLevelSecurity::SERVICE_ATTRIBUTE, true);
        }

        $this->takeKeyOffAuthorization($request, $presented);

        return $next($request);
    }

    public static function keyOf(Request $request): ?ProjectApiKey
    {
        $key = $request->attributes->get(self::ATTRIBUTE);

        return $key instanceof ProjectApiKey ? $key : null;
    }

    /**
     * Whether the request runs as the service role when no user is resolved:
     * a verified secret key without user credentials.
     */
    public static function actsAsService(Request $request): bool
    {
        return self::keyOf($request)?->kind === ProjectApiKey::SECRET && ApplyRowLevelSecurity::actsAsService($request);
    }

    /**
     * The project key of the request. A value that does not claim to be one
     * (the `apikey` of an older client) is ignored, not refused.
     */
    private function presented(Request $request): ?string
    {
        foreach ([$request->headers->get('apikey'), $request->bearerToken()] as $value) {
            if (ProjectApiKeys::claimsToBeKey($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * No bearer, or a bearer that is a project key (supabase-js sends the
     * key in both headers): nothing else may name a user.
     */
    private function withoutUserCredentials(Request $request): bool
    {
        $bearer = $request->bearerToken();

        return $bearer === null || $bearer === '' || ProjectApiKeys::claimsToBeKey($bearer);
    }

    /**
     * The verified key sent as `Authorization: Bearer` (what supabase-js does
     * without a session) names no user: it moves to `apikey`, so the guards
     * never look it up as an access token. Such a lookup runs again inside
     * the `rls` transaction (Orion resolves the user late), where `anon` may
     * not read personal_access_tokens.
     */
    private function takeKeyOffAuthorization(Request $request, string $presented): void
    {
        if ($request->bearerToken() !== $presented) {
            return;
        }

        $request->headers->remove('Authorization');
        $request->server->remove('HTTP_AUTHORIZATION');

        if (! $request->headers->has('apikey')) {
            $request->headers->set('apikey', $presented);
        }
    }

    /**
     * The /auth/v1 routes Supabase's gateway leaves open, because a browser
     * or a mail client opens them without a key (a link, a redirect of the
     * identity provider) or a verifier fetches them: OPEN_GET_ROUTES and
     * OPEN_POST_ROUTES under `supabase-auth.routes.prefix`. A key that is
     * presented is still verified there.
     */
    private function openWithoutKey(Request $request): bool
    {
        $routes = match ($request->getMethod()) {
            'GET', 'HEAD' => self::OPEN_GET_ROUTES,
            'POST' => self::OPEN_POST_ROUTES,
            default => [],
        };

        $prefix = trim((string) config('supabase-auth.routes.prefix', 'auth/v1'), '/');

        return $routes !== [] && $request->is(...array_map(static fn (string $route): string => $prefix.'/'.$route, $routes));
    }

    private function fromBrowser(Request $request): bool
    {
        foreach (self::BROWSER_HEADERS as $header) {
            if ($request->headers->has($header)) {
                return true;
            }
        }

        return str_starts_with((string) $request->userAgent(), 'Mozilla/');
    }

    private function refuse(string $code): Response
    {
        return response()->json(['message' => __('projects.'.$code), 'code' => $code], 401);
    }
}
