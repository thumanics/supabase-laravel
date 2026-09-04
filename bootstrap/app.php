<?php

use App\Helpers\ResponseServer;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\CacheResponse;
use App\Http\Middleware\CheckAdminPassword;
use App\Http\Middleware\CheckUserIsBlocked;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\ExtendSessionForRememberedUsers;
use App\Http\Middleware\FixLocaleMiddleware;
use App\Http\Middleware\InvalidateMenuCache;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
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
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(HandleCors::class);
        $middleware->statefulApi();
        // Read the signed `auth_session_minutes` marker BEFORE StartSession so the
        // session handler is constructed with the per-user lifetime.
        $middleware->prepend(ExtendSessionForRememberedUsers::class);
        // The marker is read by ExtendSessionForRememberedUsers BEFORE Sanctum's
        // stateful pipeline runs EncryptCookies. If it were encrypted the middleware
        // would see ciphertext, the HMAC check would fail, and the per-user session
        // lifetime override would silently no-op. Tampering is prevented by the HMAC
        // signature, not by encryption.
        $middleware->encryptCookies(except: [
            'jwt',
            'auth_session_minutes',
        ]);
        $middleware->alias([
            'auth' => Authenticate::class,
            'verified' => EnsureEmailIsVerified::class,
            'localFix' => FixLocaleMiddleware::class,
            'language' => SetLocale::class,
            'cache.response' => CacheResponse::class,
            'invalidate.menu.cache' => InvalidateMenuCache::class,
            // ... autres alias
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'user.is.blocked' => CheckUserIsBlocked::class,
            'isadmin' => EnsureUserIsAdmin::class,
            'admin.password' => CheckAdminPassword::class,

        ]);
        $middleware->append(
            StartSession::class,
        );
        $middleware->preventRequestForgery(except: [
            'api/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->renderable(function (MaxPaginationLimitExceededException $e, Request $request) {
            $limitExceeded = $request->input('limit');

            return ResponseServer::handleMaxPaginationLimitExceededException($limitExceeded);
        });

        $exceptions->renderable(function (NotFoundHttpException $e, Request $request) {
            return ResponseServer::notFoundHttpException($e);
        });
    })->create();
