<?php

use App\Helpers\ResponseServer;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\CacheResponse;
use App\Http\Middleware\CheckUserIsBlocked;
use App\Http\Middleware\EnforceAccessToken;
use App\Http\Middleware\EnforceMaintenance;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsureOtpIsVerified;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\ExtendSessionForRememberedUsers;
use App\Http\Middleware\FixLocaleMiddleware;
use App\Http\Middleware\InvalidateMenuCache;
use App\Http\Middleware\RecordApiMetrics;
use App\Http\Middleware\ResolveProject;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\UseStudioBranch;
use App\Http\Middleware\VerifyProjectApiKey;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Orion\Exceptions\MaxPaginationLimitExceededException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            require __DIR__.'/../routes/oauth.php';
            // Platform management API: outside the `api` group (no session, no tokens).
            require __DIR__.'/../routes/platform.php';
            // Edge Functions (/functions/v1/{name}): relayed to the edge runtime.
            require __DIR__.'/../routes/functions.php';
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(HandleCors::class);

        // Reverse proxies whose X-Forwarded-* headers are believed, so that
        // $request->ip() is the client's (the address allowlist of the personal
        // access tokens relies on it). TRUSTED_PROXIES: comma separated
        // addresses / CIDR ranges, `*` only when the application is reachable
        // through the proxy alone. Empty (the default) trusts none.
        $trusted = trim((string) env('TRUSTED_PROXIES', ''));
        $middleware->trustProxies(
            at: $trusted === '' ? null : ($trusted === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $trusted))))),
            // Never X-Forwarded-Host: the host selects the project (ResolveProject)
            // and must be the one the client really reached.
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Sanctum SPA mode: requests whose Origin/Referer is one of the
        // SANCTUM_STATEFUL_DOMAINS get the full session pipeline (encrypt cookies,
        // start session, CSRF check). Everything else is stateless and must carry
        // a Bearer token. No global StartSession: appending it used to open a
        // Redis session for every anonymous hit and made the cookie usable from
        // any origin, which is what turned the API into a CSRF target.
        $middleware->statefulApi();

        // Attach the `api` limiter (AppServiceProvider::configureRateLimiting) to
        // the api group. Without this call the limiter is never consulted.
        $middleware->throttleApi();

        // Traffic counters of Studio > Reports (cache only, off with
        // STUDIO_METRICS_ENABLED=false); first, so a throttled request counts too.
        $middleware->api(prepend: [RecordApiMetrics::class]);

        // Scoped personal access tokens (`Bearer sl_pat_…`): validated, rate limited and
        // scope-checked before packages/auth looks at the credentials (AuthenticateSession).
        $middleware->api(prepend: [EnforceAccessToken::class]);

        // Maintenance mode (Studio > Modules de la plateforme): last of the
        // group, so after the stateful session pipeline (the administrator is
        // known) and before every route middleware (`auth`).
        $middleware->api(append: [EnforceMaintenance::class]);
        // The priority list would run `auth` first (a guest would get 401, not 503).
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: EnforceMaintenance::class);

        // Read the signed `auth_session_minutes` marker BEFORE StartSession so the
        // session handler is constructed with the per-user lifetime.
        $middleware->prepend(ExtendSessionForRememberedUsers::class);

        // The marker is read by ExtendSessionForRememberedUsers BEFORE Sanctum's
        // stateful pipeline runs EncryptCookies. If it were encrypted the middleware
        // would see ciphertext, the HMAC check would fail, and the per-user session
        // lifetime override would silently no-op. Tampering is prevented by the HMAC
        // signature, not by encryption.
        $middleware->encryptCookies(except: [
            'auth_session_minutes',
        ]);

        // Hosted projects: the host selects the project BEFORE anything reads the
        // config (CORS origins, session cookie, database). No-op in single mode.
        // Prepended last on purpose: it must run before HandleCors.
        $middleware->prepend(ResolveProject::class);
        // After every global middleware (HandleCors included): the API key of a project.
        $middleware->append(VerifyProjectApiKey::class);

        $middleware->alias([
            'auth' => Authenticate::class,
            'verified' => EnsureEmailIsVerified::class,
            'otp.verified' => EnsureOtpIsVerified::class,
            'localFix' => FixLocaleMiddleware::class,
            'language' => SetLocale::class,
            'cache.response' => CacheResponse::class,
            'invalidate.menu.cache' => InvalidateMenuCache::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'user.is.blocked' => CheckUserIsBlocked::class,
            'isadmin' => EnsureUserIsAdmin::class,
            'feature' => EnsureFeatureEnabled::class,
            'studio.branch' => UseStudioBranch::class,
        ]);

        // CSRF stays enforced on the API: the Angular front primes /sanctum/csrf-cookie
        // and sends X-XSRF-TOKEN on every request (JwtInterceptor), and Sanctum only
        // runs the check on stateful (cookie-authenticated) requests. Bearer-token
        // clients are unaffected.
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // There is no server-side login page (no `login` route): always answer
        // 401 JSON instead of redirecting to the undefined route, which turned
        // into a 500 for non-JSON requests.
        // A database failure never reaches a client as it is, debug or not:
        // its text carries the SQL, the values, the host and the port of the
        // database. It is still reported with all of that (logs); the client
        // gets a generic message. The Data API and GraphQL keep their own
        // PostgREST-shaped answer: their middleware rebuilds it from the
        // exception attached to the response, with the driver message only.
        $exceptions->render(function (QueryException|PDOException $e, Request $request) {
            return new JsonResponse(['message' => __('errors.server')], 500);
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            return ResponseServer::unauthorization();
        });

        // The message names the cap (app.max_pagination), not the page size asked.
        $exceptions->renderable(function (MaxPaginationLimitExceededException $e, Request $request) {
            return ResponseServer::handleMaxPaginationLimitExceededException((int) config('app.max_pagination'));
        });

        $exceptions->renderable(function (NotFoundHttpException $e, Request $request) {
            return ResponseServer::notFoundHttpException($e);
        });
    })->create();
