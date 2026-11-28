<?php

use Illuminate\Support\Facades\Route;
use SupabaseLaravel\Auth\Http\Controllers\AdminBanController;
use SupabaseLaravel\Auth\Http\Controllers\AdminFactorController;
use SupabaseLaravel\Auth\Http\Controllers\AdminGenerateLinkController;
use SupabaseLaravel\Auth\Http\Controllers\AdminInviteController;
use SupabaseLaravel\Auth\Http\Controllers\AdminSessionController;
use SupabaseLaravel\Auth\Http\Controllers\AdminSsoProviderController;
use SupabaseLaravel\Auth\Http\Controllers\AdminUserController;
use SupabaseLaravel\Auth\Http\Controllers\AuthSettingsController;
use SupabaseLaravel\Auth\Http\Controllers\CaptchaController;
use SupabaseLaravel\Auth\Http\Controllers\ExternalProviderController;
use SupabaseLaravel\Auth\Http\Controllers\FactorController;
use SupabaseLaravel\Auth\Http\Controllers\JwksController;
use SupabaseLaravel\Auth\Http\Controllers\MagicLinkController;
use SupabaseLaravel\Auth\Http\Controllers\PasskeyController;
use SupabaseLaravel\Auth\Http\Controllers\PhoneOtpController;
use SupabaseLaravel\Auth\Http\Controllers\PublicSettingsController;
use SupabaseLaravel\Auth\Http\Controllers\ReauthenticateController;
use SupabaseLaravel\Auth\Http\Controllers\RecoveryCodeController;
use SupabaseLaravel\Auth\Http\Controllers\RecoveryController;
use SupabaseLaravel\Auth\Http\Controllers\SessionController;
use SupabaseLaravel\Auth\Http\Controllers\SignupController;
use SupabaseLaravel\Auth\Http\Controllers\SsoController;
use SupabaseLaravel\Auth\Http\Controllers\TokenController;
use SupabaseLaravel\Auth\Http\Controllers\UserController;
use SupabaseLaravel\Auth\Http\Middleware\GoTrueErrors;

Route::prefix(config('supabase-auth.routes.prefix', 'auth/v1'))
    // First: every error of the group (its limiters and guards included) also
    // carries the fields the GoTrue clients read.
    ->middleware(array_merge([GoTrueErrors::class], (array) config('supabase-auth.routes.middleware', ['api'])))
    ->name('supabase-auth.')
    ->group(function () {
        // ---- Public -----------------------------------------------------------
        Route::get('/.well-known/jwks.json', JwksController::class)->name('jwks');
        // Public forms: `auth.captcha` asks for a CAPTCHA token once an administrator
        // turned it on (the refresh of a session never needs one).
        // What a GoTrue client reads before anybody signs in.
        Route::get('/settings', [PublicSettingsController::class, 'settings'])->middleware('throttle:supabase-auth.public')->name('settings');
        Route::get('/health', [PublicSettingsController::class, 'health'])->middleware('throttle:supabase-auth.public')->name('health');
        // supabase-js signUp / resetPasswordForEmail / resend: the accounts, the
        // e-mails and the limits are those of the application (AccountFlows).
        Route::post('/signup', SignupController::class)->middleware(['auth.signup', 'throttle:supabase-auth.signup', 'auth.captcha'])->name('signup');
        Route::post('/recover', [RecoveryController::class, 'recover'])->middleware(['throttle:supabase-auth.recover', 'auth.captcha'])->name('recover');
        Route::post('/resend', [RecoveryController::class, 'resend'])->middleware(['throttle:supabase-auth.recover', 'auth.captcha'])->name('resend');
        Route::get('/captcha/challenge', [CaptchaController::class, 'challenge'])->middleware('throttle:supabase-auth.captcha')->name('captcha.challenge');
        Route::post('/token', TokenController::class)->middleware(['throttle:supabase-auth.token', 'auth.captcha:password-grant'])->name('token');
        Route::post('/magiclink', [MagicLinkController::class, 'send'])->middleware(['throttle:supabase-auth.magiclink', 'auth.captcha'])->name('magiclink');
        Route::post('/verify', [MagicLinkController::class, 'verify'])->middleware('throttle:supabase-auth.token')->name('verify');
        // The same link opened in a browser (GoTrue verifyGet): redirects with
        // `?code=` (PKCE) or the tokens in the fragment.
        Route::get('/verify', [MagicLinkController::class, 'verifyRedirect'])->middleware('throttle:supabase-auth.token')->name('verify.redirect');
        Route::get('/authorize', [ExternalProviderController::class, 'authorize'])->name('authorize');
        Route::get('/callback/{provider}', [ExternalProviderController::class, 'callback'])->name('callback');
        // `{phone}`: a code by text message; `{email}`: a magic link.
        Route::post('/otp', [MagicLinkController::class, 'otp'])->middleware(['throttle:supabase-auth.otp', 'auth.captcha'])->name('otp');
        Route::post('/otp/verify', [PhoneOtpController::class, 'verify'])->middleware('throttle:supabase-auth.sms-verify')->name('otp.verify');
        Route::post('/passkeys/sign-in/options', [PasskeyController::class, 'signInOptions'])->middleware('throttle:supabase-auth.passkey')->name('passkeys.sign-in.options');
        Route::post('/passkeys/sign-in', [PasskeyController::class, 'signIn'])->middleware('throttle:supabase-auth.passkey')->name('passkeys.sign-in');

        // The "Sign in with ..." buttons of the login page: id and name only.
        // Read at every load of that page, hence a limiter of its own: it must
        // never use up the one of the sign-ins themselves.
        Route::get('/sso/providers', [SsoController::class, 'providers'])->middleware('throttle:supabase-auth.sso-providers')->name('sso.providers');

        // Single sign-on: the callback and the assertion consumer are reached
        // from the identity provider, the exchange from the front end.
        Route::middleware('throttle:supabase-auth.sso')->group(function () {
            Route::post('/sso', [SsoController::class, 'start'])->name('sso');
            Route::get('/sso/callback', [SsoController::class, 'callback'])->name('sso.callback');
            Route::post('/sso/exchange', [SsoController::class, 'exchange'])->name('sso.exchange');
            Route::get('/sso/saml/metadata/{provider}', [SsoController::class, 'metadata'])->whereUuid('provider')->name('sso.saml.metadata');
            Route::post('/sso/saml/acs/{provider}', [SsoController::class, 'acs'])->whereUuid('provider')->name('sso.saml.acs');
        });

        // ---- Authenticated (cookie session or Bearer JWT), aal1 allowed --------
        Route::middleware(config('supabase-auth.routes.auth_middleware', ['auth:sanctum']))->group(function () {
            Route::get('/user', UserController::class)->name('user');
            Route::put('/user', [UserController::class, 'update'])->middleware('throttle:supabase-auth.mfa')->name('user.update');

            Route::get('/sessions', [SessionController::class, 'index'])->name('sessions.index');
            Route::delete('/sessions/{id}', [SessionController::class, 'destroy'])->name('sessions.destroy');
            Route::post('/logout', [SessionController::class, 'logout'])->name('logout');
            Route::post('/phone/challenge', [PhoneOtpController::class, 'challenge'])->middleware('throttle:supabase-auth.sms')->name('phone.challenge');
            // A verified number opens the account by a text message: proving
            // one needs a recent authentication, like adding a passkey. The
            // refusal comes before the code is read: it is not spent. An
            // anonymous user has nothing else to prove: verifying a number
            // makes it a permanent account.
            Route::post('/phone/verify', [PhoneOtpController::class, 'confirm'])->middleware(['throttle:supabase-auth.mfa', 'auth.reauth:,anonymous'])->name('phone.verify');

            // A passkey opens the account by itself: adding or removing one
            // needs a recent authentication, like the recovery codes.
            Route::get('/passkeys', [PasskeyController::class, 'index'])->name('passkeys.index');
            Route::post('/passkeys/options', [PasskeyController::class, 'options'])->middleware(['throttle:supabase-auth.mfa', 'auth.reauth'])->name('passkeys.options');
            Route::post('/passkeys', [PasskeyController::class, 'store'])->middleware(['throttle:supabase-auth.mfa', 'auth.reauth'])->name('passkeys.store');
            Route::delete('/passkeys/{id}', [PasskeyController::class, 'destroy'])->middleware('auth.reauth')->whereUuid('id')->name('passkeys.destroy');

            Route::get('/factors', [FactorController::class, 'index'])->name('factors.index');
            Route::post('/factors', [FactorController::class, 'store'])->middleware('throttle:supabase-auth.mfa')->name('factors.store');
            Route::post('/factors/{factor}/challenge', [FactorController::class, 'challenge'])->middleware('throttle:supabase-auth.mfa')->name('factors.challenge');
            Route::post('/factors/{factor}/verify', [FactorController::class, 'verify'])->middleware('throttle:supabase-auth.mfa')->name('factors.verify');
            Route::delete('/factors/{factor}', [FactorController::class, 'destroy'])->middleware('auth.aal2')->name('factors.destroy');

            Route::post('/recovery-codes', [RecoveryCodeController::class, 'store'])->middleware(['auth.aal2', 'auth.reauth'])->name('recovery-codes.store');
            Route::post('/recovery-codes/verify', [RecoveryCodeController::class, 'verify'])->middleware('throttle:supabase-auth.mfa')->name('recovery-codes.verify');

            Route::post('/reauthenticate', ReauthenticateController::class)->middleware('throttle:supabase-auth.mfa')->name('reauthenticate');

            // ---- Administrators (auth.admin of supabase-js) -----------------------
            // Reading is open to the admin role; every write also needs a recent
            // authentication (auth.reauth), like the factor reset. The GoTrue
            // administration of the accounts (`auth.admin`, AuthorizeAdministration)
            // also takes the service (Supabase's service_role key), which skips
            // both; the SSO providers and the settings keep needing a person.
            $admin = (array) config('supabase-auth.routes.admin_middleware', []);
            $adminWrite = array_merge(['auth.reauth'], $admin);
            $accounts = ['auth.admin'];
            $accountsWrite = ['auth.admin:write'];

            Route::delete('/admin/users/{user}/factors', [AdminFactorController::class, 'reset'])
                ->middleware($accountsWrite)
                ->whereNumber('user')
                ->name('admin.factors.reset');

            Route::post('/admin/invite', [AdminInviteController::class, 'store'])->middleware($accountsWrite)->name('admin.invite');

            Route::get('/admin/users/{user}/sessions', [AdminSessionController::class, 'index'])->middleware($accounts)->whereNumber('user')->name('admin.sessions.index');
            Route::delete('/admin/users/{user}/sessions', [AdminSessionController::class, 'destroyAll'])->middleware($accountsWrite)->whereNumber('user')->name('admin.sessions.destroy-all');
            Route::delete('/admin/users/{user}/sessions/{id}', [AdminSessionController::class, 'destroy'])->middleware($accountsWrite)->whereNumber('user')->whereUuid('id')->name('admin.sessions.destroy');

            Route::post('/admin/users/{user}/ban', [AdminBanController::class, 'ban'])->middleware($accountsWrite)->whereNumber('user')->name('admin.users.ban');
            Route::post('/admin/users/{user}/unban', [AdminBanController::class, 'unban'])->middleware($accountsWrite)->whereNumber('user')->name('admin.users.unban');

            // GoTrue admin users API (auth.admin.listUsers, createUser,
            // getUserById, updateUserById, deleteUser, generateLink,
            // mfa.listFactors, mfa.deleteFactor): reading with the admin
            // role, every write after a recent authentication. A generated
            // link opens the account: a write.
            Route::get('/admin/users', [AdminUserController::class, 'index'])->middleware($accounts)->name('admin.users.index');
            Route::post('/admin/users', [AdminUserController::class, 'store'])->middleware($accountsWrite)->name('admin.users.store');
            Route::get('/admin/users/{user}', [AdminUserController::class, 'show'])->middleware($accounts)->whereNumber('user')->name('admin.users.show');
            Route::put('/admin/users/{user}', [AdminUserController::class, 'update'])->middleware($accountsWrite)->whereNumber('user')->name('admin.users.update');
            Route::delete('/admin/users/{user}', [AdminUserController::class, 'destroy'])->middleware($accountsWrite)->whereNumber('user')->name('admin.users.destroy');
            Route::post('/admin/generate_link', [AdminGenerateLinkController::class, 'store'])->middleware($accountsWrite)->name('admin.generate-link');
            Route::get('/admin/users/{user}/factors', [AdminFactorController::class, 'index'])->middleware($accounts)->whereNumber('user')->name('admin.factors.index');
            Route::delete('/admin/users/{user}/factors/{factor}', [AdminFactorController::class, 'destroy'])->middleware($accountsWrite)->whereNumber('user')->whereUuid('factor')->name('admin.factors.destroy');
            // Identity providers of the single sign-on. Whoever adds one decides
            // who signs in for its domains: reauthentication on every write.
            Route::get('/admin/sso/providers', [AdminSsoProviderController::class, 'index'])->middleware($admin)->name('admin.sso.providers.index');
            Route::post('/admin/sso/providers', [AdminSsoProviderController::class, 'store'])->middleware($adminWrite)->name('admin.sso.providers.store');
            Route::get('/admin/sso/providers/{id}', [AdminSsoProviderController::class, 'show'])->middleware($admin)->whereUuid('id')->name('admin.sso.providers.show');
            Route::put('/admin/sso/providers/{id}', [AdminSsoProviderController::class, 'update'])->middleware($adminWrite)->whereUuid('id')->name('admin.sso.providers.update');
            Route::delete('/admin/sso/providers/{id}', [AdminSsoProviderController::class, 'destroy'])->middleware($adminWrite)->whereUuid('id')->name('admin.sso.providers.destroy');

            // Auth settings of the platform (Supabase dashboard: Authentication >
            // General configuration). Administrators only: the route middleware
            // and the Form Requests both check it. Changing them (closing the
            // sign-ups, dropping MFA for administrators, longer tokens...) also
            // needs a recent authentication, like the reset of the factors.
            Route::middleware((array) config('supabase-auth.routes.admin_middleware', []))->group(function () {
                Route::get('/admin/settings', [AuthSettingsController::class, 'show'])->name('admin.settings.show');
                Route::match(['put', 'patch'], '/admin/settings', [AuthSettingsController::class, 'update'])->middleware('auth.reauth')->name('admin.settings.update');
            });
        });
    });
