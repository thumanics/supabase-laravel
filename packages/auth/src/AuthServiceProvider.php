<?php

namespace SupabaseLaravel\Auth;

use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\RequestGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Console\KeysCommand;
use SupabaseLaravel\Auth\Console\PruneAnonymousUsersCommand;
use SupabaseLaravel\Auth\Console\PruneCommand;
use SupabaseLaravel\Auth\Contracts\CaptchaVerifier;
use SupabaseLaravel\Auth\Contracts\EmailOtpSender;
use SupabaseLaravel\Auth\Contracts\SecretStore;
use SupabaseLaravel\Auth\Contracts\SmsSender;
use SupabaseLaravel\Auth\Contracts\WebAuthnFactor;
use SupabaseLaravel\Auth\Guards\JwtGuard;
use SupabaseLaravel\Auth\Http\Middleware\ApplyAuthSettings;
use SupabaseLaravel\Auth\Http\Middleware\AuthenticateSession;
use SupabaseLaravel\Auth\Http\Middleware\AuthorizeAdministration;
use SupabaseLaravel\Auth\Http\Middleware\EnsureAal2;
use SupabaseLaravel\Auth\Http\Middleware\EnsureCaptcha;
use SupabaseLaravel\Auth\Http\Middleware\EnsureRecentAuthentication;
use SupabaseLaravel\Auth\Http\Middleware\EnsureSignupEnabled;
use SupabaseLaravel\Auth\Listeners\EndSessionOnLogout;
use SupabaseLaravel\Auth\Listeners\RecordAuthEvents;
use SupabaseLaravel\Auth\Listeners\StartSessionOnLogin;
use SupabaseLaravel\Auth\Services\AuditLogger;
use SupabaseLaravel\Auth\Services\BanService;
use SupabaseLaravel\Auth\Services\Captcha\CaptchaManager;
use SupabaseLaravel\Auth\Services\Captcha\PowCaptcha;
use SupabaseLaravel\Auth\Services\EmailChangeService;
use SupabaseLaravel\Auth\Services\EncryptedSecretStore;
use SupabaseLaravel\Auth\Services\Hibp;
use SupabaseLaravel\Auth\Services\InvitationService;
use SupabaseLaravel\Auth\Services\Jwt;
use SupabaseLaravel\Auth\Services\KeyManager;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Services\OtpzEmailOtpSender;
use SupabaseLaravel\Auth\Services\PasskeyFactor;
use SupabaseLaravel\Auth\Services\PasskeyService;
use SupabaseLaravel\Auth\Services\PhoneOtpService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Services\Sms\AndroidGatewaySmsSender;
use SupabaseLaravel\Auth\Services\Sms\LogSmsSender;
use SupabaseLaravel\Auth\Services\Sms\TwilioSmsSender;
use SupabaseLaravel\Auth\Services\Sso\JwksKeys;
use SupabaseLaravel\Auth\Services\Sso\OidcClient;
use SupabaseLaravel\Auth\Services\Sso\SamlClient;
use SupabaseLaravel\Auth\Services\Sso\SsoService;
use SupabaseLaravel\Auth\Services\TokenService;
use SupabaseLaravel\Auth\Settings\AuthSettings;
use SupabaseLaravel\Auth\Support\UrlGuard;

class AuthServiceProvider extends ServiceProvider
{
    public const GUARD = 'supabase-jwt';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/supabase-auth.php', 'supabase-auth');

        $this->app->singleton(AuditLogger::class);
        $this->app->singleton(SessionManager::class);
        $this->app->singleton(KeyManager::class);
        $this->app->singleton(Jwt::class);
        $this->app->singleton(TokenService::class);
        $this->app->singleton(MfaService::class);
        $this->app->singleton(Hibp::class);
        $this->app->singleton(BanService::class);
        $this->app->singleton(InvitationService::class);
        $this->app->singleton(AuthSettings::class);
        $this->app->singleton(PhoneOtpService::class);
        $this->app->singleton(EmailChangeService::class);
        $this->app->bindIf(SmsSender::class, function ($app): SmsSender {
            $driver = (string) config('supabase-auth.sms.driver', 'log');

            return match ($driver) {
                'log' => $app->make(LogSmsSender::class),
                'twilio' => $app->make(TwilioSmsSender::class),
                'android_gateway' => $app->make(AndroidGatewaySmsSender::class),
                default => $app->make($driver),
            };
        });
        $this->app->bind(EmailOtpSender::class, OtpzEmailOtpSender::class);
        // The CAPTCHA of the public forms: the verifier is the provider chosen
        // in the settings, resolved at each use.
        $this->app->singleton(PowCaptcha::class);
        $this->app->singleton(CaptchaManager::class);
        $this->app->bind(CaptchaVerifier::class, fn ($app): CaptchaVerifier => $app->make(CaptchaManager::class)->verifier());
        $this->app->singleton(PasskeyService::class);
        $this->app->singleton(SsoService::class);
        $this->app->singleton(JwksKeys::class);
        $this->app->singleton(OidcClient::class);
        // Where the client secret of an OpenID Connect provider is kept:
        // encrypted in place, unless the application has a vault for it.
        $this->app->bindIf(SecretStore::class, EncryptedSecretStore::class);
        $this->app->singleton(SamlClient::class);
        $this->app->singleton(UrlGuard::class);
        // The `webauthn` second factor is the passkeys of the package, unless
        // the application bound its own or the library is not installed.
        if (PasskeyService::available()) {
            $this->app->bindIf(WebAuthnFactor::class, PasskeyFactor::class);
        }

        $this->registerGuard();
    }

    public function boot(Router $router, Kernel $kernel): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'supabase-auth');

        $this->publishes([
            __DIR__.'/../config/supabase-auth.php' => config_path('supabase-auth.php'),
        ], 'supabase-auth-config');

        $router->aliasMiddleware('auth.session', AuthenticateSession::class);
        $router->aliasMiddleware('auth.aal2', EnsureAal2::class);
        $router->aliasMiddleware('auth.reauth', EnsureRecentAuthentication::class);
        $router->aliasMiddleware('auth.admin', AuthorizeAdministration::class);
        $router->aliasMiddleware('auth.signup', EnsureSignupEnabled::class);
        $router->aliasMiddleware('auth.captcha', EnsureCaptcha::class);

        // Every /api request (and every /auth/v1 one): load the device
        // session, enforce its expiry, expose auth.session_id / auth.aal.
        $router->pushMiddlewareToGroup('api', AuthenticateSession::class);

        // First of the group: the auth settings stored by an administrator
        // (auth_settings) override the config of this request.
        $router->prependMiddlewareToGroup('api', ApplyAuthSettings::class);

        $this->registerListeners();
        $this->registerRateLimiters();
        $this->registerSsoExemptions();
        $this->allowCorsOnAuthRoutes();

        if (config('supabase-auth.routes.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/auth.php');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([KeysCommand::class, PruneCommand::class, PruneAnonymousUsersCommand::class]);
        }
    }

    /**
     * `supabase-jwt` guard: Bearer ES256 access tokens. It is appended to
     * Sanctum's guard list so `auth:sanctum` tries the session cookie first,
     * then the JWT, then a personal access token.
     */
    private function registerGuard(): void
    {
        $this->app->booting(function (Application $app) {
            $config = $app['config'];

            if ($config->get('auth.guards.'.self::GUARD) === null) {
                $config->set('auth.guards.'.self::GUARD, [
                    'driver' => self::GUARD,
                    'provider' => $config->get('auth.defaults.provider', 'users'),
                ]);
            }

            $guards = (array) $config->get('sanctum.guard', ['web']);
            if (! in_array(self::GUARD, $guards, true)) {
                $guards[] = self::GUARD;
                $config->set('sanctum.guard', $guards);
            }
        });

        Auth::extend(self::GUARD, function (Application $app, string $name, array $config) {
            $provider = $app[AuthFactory::class]->createUserProvider($config['provider'] ?? null);

            return tap(new RequestGuard(
                new JwtGuard($app[Jwt::class], $app[SessionManager::class], $provider),
                $app['request'],
                $provider,
            ), fn ($guard) => $app->refresh('request', $guard, 'setRequest'));
        });
    }

    private function registerListeners(): void
    {
        Event::listen(Login::class, StartSessionOnLogin::class);
        Event::listen(Logout::class, EndSessionOnLogout::class);
        Event::listen(CurrentDeviceLogout::class, EndSessionOnLogout::class);
        Event::listen(Failed::class, [RecordAuthEvents::class, 'handleFailed']);
        Event::listen(PasswordReset::class, [RecordAuthEvents::class, 'handlePasswordReset']);
        // A verified e-mail kills the invitation links still pending.
        Event::listen(Verified::class, function (Verified $event): void {
            if ($event->user instanceof Authenticatable) {
                app(InvitationService::class)->forgetPendingLinks($event->user);
            }
        });
    }

    private function registerRateLimiters(): void
    {
        $byEmailAndIp = fn (Request $request): string => Str::lower((string) $request->input('email')).'|'.$request->ip();
        // Each of these requests may send an e-mail to an address the caller
        // chose: the limits per address and e-mail do not stop one client
        // walking through a list of addresses, this one does.
        $mailsPerIp = fn (Request $request, string $bucket): Limit => Limit::perHour(max(1, (int) config('supabase-auth.rate_limits.mails_per_ip_per_hour', 20)))
            ->by($bucket.'|'.$request->ip());

        // The pair, then the account alone whatever the IP (distributed
        // guessing): this endpoint checks passwords too.
        // A request without an e-mail (refresh grant, /verify with the token
        // alone) is counted by its address only: keyed by an empty e-mail,
        // the second limit would be one bucket for every client.
        RateLimiter::for('supabase-auth.token', function (Request $request) use ($byEmailAndIp): array {
            $email = strtolower(trim((string) $request->input('email')));
            $limits = [Limit::perMinute($email === '' ? 30 : 10)->by('sb-token|'.$byEmailAndIp($request))];

            if ($email !== '') {
                $limits[] = Limit::perMinute(30)->by('sb-token-email|'.$email);
            }

            return $limits;
        });
        RateLimiter::for('supabase-auth.mfa', fn (Request $request) => Limit::perMinute(10)->by('sb-mfa|'.($request->user()?->getAuthIdentifier() ?: 'guest|'.$request->ip())));
        // A code costs money to send and is short: few per number and per address.
        RateLimiter::for('supabase-auth.sms', fn (Request $request) => [
            Limit::perMinute(3)->by('sb-sms|'.preg_replace('/\D+/', '', (string) $request->input('phone')).'|'.$request->ip()),
            Limit::perHour(10)->by('sb-sms-number|'.preg_replace('/\D+/', '', (string) ($request->input('phone') ?: $request->user()?->getAuthIdentifier()))),
        ]);
        // Sign-in with a passkey: nothing to guess (the answer is a signature)
        // and often no e-mail to count by, hence per IP address only. Two
        // requests make one sign-in.
        RateLimiter::for('supabase-auth.passkey', fn (Request $request) => Limit::perMinute(20)->by('sb-passkey|'.$request->ip()));
        // Guessing a code: per number and address, then per number alone
        // whatever the address (the limiter of /token is keyed by e-mail,
        // which these requests do not carry).
        RateLimiter::for('supabase-auth.sms-verify', fn (Request $request) => [
            Limit::perMinute(10)->by('sb-sms-verify|'.preg_replace('/\D+/', '', (string) $request->input('phone')).'|'.$request->ip()),
            Limit::perMinute(30)->by('sb-sms-verify-number|'.preg_replace('/\D+/', '', (string) $request->input('phone'))),
        ]);
        // Nothing to guess here either (state, code and assertion are random
        // or signed); the limit keeps one address from making the server
        // call the providers in a loop.
        RateLimiter::for('supabase-auth.sso', fn (Request $request) => Limit::perMinute(30)->by('sb-sso|'.$request->ip()));
        // The list of the login buttons: asked by every visitor of the login
        // page, many of them behind one address.
        RateLimiter::for('supabase-auth.sso-providers', fn (Request $request) => Limit::perMinute(300)->by('sb-sso-providers|'.$request->ip()));
        // A challenge costs the server a hash and nothing to ask for.
        RateLimiter::for('supabase-auth.captcha', fn (Request $request) => Limit::perMinute(60)->by('sb-captcha|'.$request->ip()));
        // POST /auth/v1/otp: the limits of the text message for `{phone}`,
        // those of the magic link for `{email}`.
        RateLimiter::for('supabase-auth.otp', fn (Request $request) => $request->filled('phone') || ! $request->filled('email')
            ? [
                Limit::perMinute(3)->by('sb-sms|'.preg_replace('/\D+/', '', (string) $request->input('phone')).'|'.$request->ip()),
                Limit::perHour(10)->by('sb-sms-number|'.(preg_replace('/\D+/', '', (string) $request->input('phone')) ?: 'none|'.$request->ip())),
            ]
            : [Limit::perMinute(3)->by('sb-magic|'.$byEmailAndIp($request)), $mailsPerIp($request, 'sb-magic-ip')]);
        // Sign-up: per address and e-mail, then per address alone (one
        // address creating accounts in a loop).
        // An anonymous sign-in (neither e-mail nor phone) also has the limit
        // of its own GoTrue has (RATE_LIMIT_ANONYMOUS_USERS).
        RateLimiter::for('supabase-auth.signup', fn (Request $request) => array_merge([
            Limit::perMinute(5)->by('sb-signup|'.$byEmailAndIp($request)),
            Limit::perHour(30)->by('sb-signup-ip|'.$request->ip()),
        ], $request->filled('email') || $request->filled('phone') ? [] : [
            Limit::perHour(max(1, (int) config('supabase-auth.rate_limits.anonymous_sign_ins_per_ip_per_hour', 30)))->by('sb-signup-anonymous|'.$request->ip()),
        ]));
        // Each request may send an e-mail: few per address, and per e-mail
        // whatever the address (a mailbox must not be flooded from many),
        // then per address whatever the e-mail (/recover and /resend together).
        RateLimiter::for('supabase-auth.recover', fn (Request $request) => [
            Limit::perMinute(3)->by('sb-recover|'.$byEmailAndIp($request)),
            Limit::perHour(10)->by('sb-recover-email|'.(Str::lower(trim((string) $request->input('email'))) ?: 'none|'.$request->ip())),
            $mailsPerIp($request, 'sb-recover-ip'),
        ]);
        // Public, read at the start of a client: nothing to guess.
        RateLimiter::for('supabase-auth.public', fn (Request $request) => Limit::perMinute(120)->by('sb-public|'.$request->ip()));
        RateLimiter::for('supabase-auth.magiclink', fn (Request $request) => [
            Limit::perMinute(3)->by('sb-magic|'.$byEmailAndIp($request)),
            $mailsPerIp($request, 'sb-magic-ip'),
        ]);
    }

    /**
     * Two requests of a single sign-on do not come from the front end.
     * The cookie binding a sign-in to its browser is set by a request of
     * the front end (stateful: cookies encrypted) and read on the return
     * from the provider (stateless: cookies as sent), so it is left as it
     * is: a random value, of which the server only keeps a hash. And the
     * SAML answer is posted by the identity provider, which has no CSRF
     * token to send; the signed assertion and the request id authenticate
     * it.
     */
    private function registerSsoExemptions(): void
    {
        EncryptCookies::except([SsoService::COOKIE]);

        $prefix = trim((string) config('supabase-auth.routes.prefix', 'auth/v1'), '/');

        // Laravel 12 only has the former name of the middleware.
        $csrf = class_exists(PreventRequestForgery::class) ? PreventRequestForgery::class : ValidateCsrfToken::class;
        $csrf::except([$prefix.'/sso/saml/acs/*']);
    }

    private function allowCorsOnAuthRoutes(): void
    {
        $paths = (array) config('cors.paths', []);
        $pattern = trim((string) config('supabase-auth.routes.prefix', 'auth/v1'), '/').'/*';

        if (! in_array($pattern, $paths, true)) {
            config(['cors.paths' => array_merge($paths, [$pattern])]);
        }
    }
}
