<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    | Every endpoint of the package lives under `prefix` (Supabase: /auth/v1)
    | and runs inside the `api` middleware group, so the Sanctum stateful
    | pipeline (cookie + CSRF) and the global `api` limiter apply.
    */
    'routes' => [
        'enabled' => env('AUTH_ROUTES_ENABLED', true),
        'prefix' => 'auth/v1',
        'middleware' => ['api'],
        // Guard of the authenticated endpoints: cookie session, Bearer ES256
        // JWT (supabase-jwt guard) or Sanctum personal token.
        'auth_middleware' => ['auth:sanctum'],
        // Middleware guarding the /auth/v1/admin/* endpoints (with auth.reauth).
        'admin_middleware' => ['role:admin'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Settings an administrator changes at runtime (auth_settings)
    |--------------------------------------------------------------------------
    | The "General configuration" page of the Supabase dashboard
    | (https://supabase.com/docs/guides/auth/general-configuration). The
    | values below are the defaults; GET/PUT /auth/v1/admin/settings stores
    | overrides in the auth_settings table, cached `cache_ttl_seconds` and
    | applied to this config at the start of every request of the `api`
    | group. The lifetimes and the providers are the keys further down
    | (sessions.*, jwt.ttl_seconds, refresh.ttl_minutes, external.providers).
    */
    'settings' => [
        // Allow new users to sign up (alias `auth.signup` on the sign-up route).
        'signup_enabled' => (bool) env('AUTH_SIGNUP_ENABLED', true),
        // Minimum length of every NEW password (GOTRUE_PASSWORD_MIN_LENGTH).
        'password_min_length' => (int) env('AUTH_PASSWORD_MIN_LENGTH', 12),
        // Accounts holding one of `admin_roles` must reach aal2.
        'mfa_required_for_admins' => (bool) env('AUTH_MFA_REQUIRED_FOR_ADMINS', false),
        // POST /auth/v1/signup without an e-mail or a phone creates an
        // anonymous user (GOTRUE_EXTERNAL_ANONYMOUS_USERS_ENABLED).
        'enable_anonymous_sign_ins' => (bool) env('AUTH_ENABLE_ANONYMOUS_SIGN_INS', false),
        'cache_key' => 'supabase-auth.settings',
        'cache_ttl_seconds' => 300,
    ],

    /*
    |--------------------------------------------------------------------------
    | CAPTCHA on the public forms (alias `auth.captcha`)
    |--------------------------------------------------------------------------
    | Sign-in with a password, sign-up, forgot password, magic link, code by
    | text message, resend of the verification e-mail. Off by default;
    | `enabled` and `provider` are also editable by an administrator
    | (auth_settings), the rest is environment only.
    |
    | `pow` (default): a proof of work solved by the browser, self-hosted, no
    | third party (the ALTCHA scheme): GET /auth/v1/captcha/challenge, the
    | browser finds the secret number below `maxnumber` and sends it back.
    | `turnstile` / `hcaptcha`: verified against their siteverify endpoint
    | with CAPTCHA_SECRET; CAPTCHA_SITE_KEY is public (shown to the front).
    | `fail_open`: let the request through when the provider cannot be
    | reached (default: refuse it, 503 `captcha_unavailable`).
    */
    'captcha' => [
        'enabled' => (bool) env('AUTH_CAPTCHA_ENABLED', false),
        'provider' => env('AUTH_CAPTCHA_PROVIDER', 'pow'),
        'site_key' => env('CAPTCHA_SITE_KEY'),
        'secret' => env('CAPTCHA_SECRET'),
        'fail_open' => (bool) env('CAPTCHA_FAIL_OPEN', false),
        'timeout' => 5,
        'pow' => [
            // The browser tries up to this many numbers (about half on
            // average): 50 000 is about a second on a phone.
            'maxnumber' => (int) env('CAPTCHA_POW_MAXNUMBER', 50000),
            // Lifetime of a challenge, and of its single-use mark.
            'ttl_seconds' => (int) env('CAPTCHA_POW_TTL', 300),
        ],
    ],

    // Roles (spatie/laravel-permission `hasAnyRole`) that may read and change
    // the settings above, and that `mfa_required_for_admins` applies to.
    'admin_roles' => ['admin'],

    /*
    |--------------------------------------------------------------------------
    | Device sessions (auth_sessions)
    |--------------------------------------------------------------------------
    | One row per login (browser session or token client). A session is
    | refused once idle for `idle_timeout_minutes` or older than
    | `max_lifetime_minutes` (null disables the limit). `last_seen_at` is only
    | rewritten when older than `touch_interval_seconds`.
    */
    'sessions' => [
        'idle_timeout_minutes' => env('AUTH_SESSION_IDLE_MINUTES', 10080),
        'max_lifetime_minutes' => env('AUTH_SESSION_MAX_MINUTES', 43200),
        'touch_interval_seconds' => 60,
        // Browser logins: use the per-user lifetime (users.session_normal /
        // session_expiration) as the idle timeout, like the Laravel session.
        'idle_from_user_lifetime' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Access / refresh tokens (non-browser clients)
    |--------------------------------------------------------------------------
    */
    'jwt' => [
        'issuer' => env('AUTH_JWT_ISSUER', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/auth/v1'),
        'audience' => env('AUTH_JWT_AUDIENCE', 'authenticated'),
        'ttl_seconds' => (int) env('AUTH_JWT_TTL', 3600),
        // Claim `sub`: the user primary key (`id`) or the `uuid` column.
        'subject' => env('AUTH_JWT_SUBJECT', 'id'),
        'leeway_seconds' => 5,
        // Generate the first signing key on demand when none exists.
        'auto_generate_key' => true,
    ],

    'refresh' => [
        'ttl_minutes' => (int) env('AUTH_REFRESH_TTL_MINUTES', 43200),
        // A rotated token presented again inside this window is a retry
        // (flaky network); outside it the whole session is revoked.
        'reuse_interval_seconds' => (int) env('AUTH_REFRESH_REUSE_INTERVAL', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | MFA
    |--------------------------------------------------------------------------
    */
    'mfa' => [
        'totp' => [
            'issuer' => env('AUTH_TOTP_ISSUER', env('APP_NAME', 'Laravel')),
            'digits' => 6,
            'period' => 30,
            'window' => 1,
            'max_unverified_factors' => 5,
        ],
        'challenge_ttl_seconds' => 300,
        'recovery_codes' => [
            'count' => 8,
            'length' => 10,
        ],
        'email_factor_enabled' => true,
        'email' => [
            // Class with handle(string $email): Otp sending the e-mail code;
            // null = the application's SendUserOtp when it exists, else otpz.
            'sender' => null,
        ],
        // Sessions of accounts with a verified factor (or the legacy e-mail
        // OTP setting) are reported as `auth.mfa_required` and stay behind
        // the application's second-factor gate until they reach aal2.
        'enforce_for_verified_factors' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Reauthentication for sensitive actions
    |--------------------------------------------------------------------------
    | `auth.reauth[:minutes]` accepts a session whose password (or second
    | factor) was verified within this many minutes.
    */
    'reauth' => [
        'window_minutes' => (int) env('AUTH_REAUTH_WINDOW_MINUTES', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limits
    |--------------------------------------------------------------------------
    | POST /recover and /resend (counted together), then /otp with an e-mail
    | and /magiclink (counted together): requests one address may send per
    | hour, whatever the e-mail it names. It comes on top of the limits per
    | address and e-mail. Behind a proxy, the address is the visitor's only
    | when the proxy is trusted (TRUSTED_PROXIES of the application).
    */
    'rate_limits' => [
        'mails_per_ip_per_hour' => (int) env('AUTH_MAILS_PER_IP_PER_HOUR', 20),
        // Anonymous sign-ins one address may make per hour
        // (GOTRUE_RATE_LIMIT_ANONYMOUS_USERS), on top of those of the sign-up.
        'anonymous_sign_ins_per_ip_per_hour' => (int) env('AUTH_RATE_LIMIT_ANONYMOUS_USERS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Have I Been Pwned (k-anonymity)
    |--------------------------------------------------------------------------
    */
    'hibp' => [
        'enabled' => (bool) env('AUTH_HIBP_ENABLED', true),
        'endpoint' => 'https://api.pwnedpasswords.com/range/',
        'timeout_seconds' => 3,
        // When the service is unreachable: refuse the password (true) or
        // accept it and log (false).
        'fail_closed' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Audit log
    |--------------------------------------------------------------------------
    */
    'audit' => [
        'enabled' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Magic links
    |--------------------------------------------------------------------------
    */
    'magic_link' => [
        'enabled' => (bool) env('AUTH_MAGIC_LINK_ENABLED', true),
        'ttl_minutes' => 15,
        // Front-end page that reads the token and calls POST /auth/v1/verify.
        'redirect' => env('AUTH_MAGIC_LINK_REDIRECT', rtrim((string) env('FRONTEND_URL', 'http://localhost:4200'), '/').'/auth/magic-link'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Redirects (GoTrue `redirect_to`, GOTRUE_URI_ALLOW_LIST)
    |--------------------------------------------------------------------------
    | The only origins (with an optional path prefix) a client may ask a link
    | of an e-mail or an OAuth sign-in to send the browser back to (comma
    | separated in AUTH_REDIRECT_URLS); any other `redirect_to` gets the
    | default page of the flow, as GoTrue falls back to its SITE_URL.
    */
    'redirect_allow_list' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'AUTH_REDIRECT_URLS',
        rtrim((string) env('FRONTEND_URL', 'http://localhost:4200'), '/'),
    ))))),

    /*
    |--------------------------------------------------------------------------
    | PKCE (clients created with `flowType: 'pkce'`)
    |--------------------------------------------------------------------------
    | A sign-in started with `code_challenge` ends with `?code=` in the
    | redirect instead of tokens in the fragment; POST
    | /auth/v1/token?grant_type=pkce trades it, with the verifier, for the
    | session. `auth_code_ttl_seconds`: lifetime of that code
    | (GOTRUE_EXTERNAL_FLOW_STATE_EXPIRY_DURATION, five minutes).
    | `recovery_ttl_seconds`: lifetime of the flow of a password recovery,
    | which must match the reset link the application mails (null: the
    | broker's `auth.passwords.users.expire` minutes).
    */
    'pkce' => [
        'auth_code_ttl_seconds' => (int) env('AUTH_PKCE_AUTH_CODE_TTL', 300),
        'recovery_ttl_seconds' => env('AUTH_PKCE_RECOVERY_TTL') !== null ? (int) env('AUTH_PKCE_RECOVERY_TTL') : null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Anonymous users (signInAnonymously)
    |--------------------------------------------------------------------------
    | Allowed by the setting `enable_anonymous_sign_ins` above. `default_role`:
    | role given to a new anonymous account (null: none; never an
    | administrator role). `cleanup_after_days`: age after which
    | `php artisan supabase-auth:prune-anonymous` deletes the anonymous
    | accounts never converted.
    */
    'anonymous' => [
        'default_role' => env('AUTH_ANONYMOUS_DEFAULT_ROLE'),
        'cleanup_after_days' => (int) env('AUTH_ANONYMOUS_CLEANUP_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Change of e-mail address (updateUser({ email }))
    |--------------------------------------------------------------------------
    | PUT /auth/v1/user with a new address e-mails a single-use link to THAT
    | address; the account keeps its address until POST /auth/v1/verify
    | (`type=email_change`) confirms the new one. The `redirect_to` a client
    | sends is never put in an e-mail: the link always opens `redirect`.
    */
    'email_change' => [
        'ttl_minutes' => (int) env('AUTH_EMAIL_CHANGE_TTL_MINUTES', 60),
        // Front-end page that reads the token and calls POST /auth/v1/verify.
        'redirect' => env('AUTH_EMAIL_CHANGE_REDIRECT', rtrim((string) env('FRONTEND_URL', 'http://localhost:4200'), '/').'/auth/email-change'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Links generated by an administrator (auth.admin.generateLink)
    |--------------------------------------------------------------------------
    | POST /auth/v1/admin/generate_link mints the link of a flow and answers
    | it instead of e-mailing it. The pages opened are those of the e-mails
    | (magic_link, invite, email_change), plus `recovery_redirect` for a
    | recovery link (it opens a session in which the password is set).
    | `action_link` is GET /auth/v1/verify; a `redirect_to` is only kept when
    | it is on `redirect_allow_list`.
    */
    'generate_link' => [
        'recovery_ttl_minutes' => (int) env('AUTH_RECOVERY_LINK_TTL_MINUTES', 60),
        'recovery_redirect' => env('AUTH_RECOVERY_REDIRECT', rtrim((string) env('FRONTEND_URL', 'http://localhost:4200'), '/').'/auth/recovery'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Administration of the accounts (auth.admin.listUsers, createUser...)
    |--------------------------------------------------------------------------
    | GET /auth/v1/admin/users answers at most `max_per_page` users per page
    | (each one is read with its identities, roles and factors).
    */
    'admin_users' => [
        'default_per_page' => 50,
        'max_per_page' => 1000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Sign-in by text message (signInWithOtp({ phone }))
    |--------------------------------------------------------------------------
    | POST /auth/v1/otp sends a code to an account whose phone number is
    | verified (POST /auth/v1/phone/challenge then /phone/verify, signed in);
    | POST /auth/v1/otp/verify opens the session. Off by default.
    |
    | `driver`: `log` (development, the code is written to the log),
    | `twilio`, or the class of another SupabaseLaravel\Auth\Contracts\SmsSender.
    | `template`: :code, :app and :minutes are replaced.
    */
    'sms' => [
        'enabled' => (bool) env('AUTH_SMS_ENABLED', false),
        'driver' => env('AUTH_SMS_DRIVER', 'log'),
        'code_length' => 6,
        'ttl_seconds' => 300,
        'max_attempts' => 5,
        'timeout' => 10,
        'template' => env('AUTH_SMS_TEMPLATE', ':app: your code is :code (valid :minutes min).'),
        'twilio' => [
            'account_sid' => env('TWILIO_ACCOUNT_SID'),
            'auth_token' => env('TWILIO_AUTH_TOKEN'),
            'from' => env('TWILIO_FROM'),
            'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID'),
            // Optional: the public URL of POST /api/sms/webhooks/twilio (delivery reports).
            'status_callback' => env('TWILIO_STATUS_CALLBACK'),
        ],
        // Driver `android_gateway`: a phone running "SMS Gateway for Android"
        // in local server mode (https://docs.sms-gate.app); the message
        // leaves with its SIM card. URL like http://192.168.1.50:8080.
        'android_gateway' => [
            'url' => env('SMS_GATEWAY_URL'),
            // `/message` on the phone itself (local server mode),
            // `/api/3rdparty/v1/messages` on a private server.
            'path' => env('SMS_GATEWAY_PATH', '/message'),
            'username' => env('SMS_GATEWAY_USERNAME'),
            'password' => env('SMS_GATEWAY_PASSWORD'),
            // 1 to 3 on a phone with several SIM cards; empty: its default.
            'sim_number' => env('SMS_GATEWAY_SIM'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Invitations (auth.admin.inviteUserByEmail)
    |--------------------------------------------------------------------------
    | POST /auth/v1/admin/invite creates the account unconfirmed and e-mails a
    | single-use link (same one-time token table as the magic link). The
    | front-end page reads the token and calls POST /auth/v1/verify with
    | `type=invite`, which confirms the e-mail and opens the session.
    */
    'users_table' => 'users',

    'invite' => [
        'ttl_minutes' => (int) env('AUTH_INVITE_TTL_MINUTES', 1440),
        'redirect' => env('AUTH_INVITE_REDIRECT', rtrim((string) env('FRONTEND_URL', 'http://localhost:4200'), '/').'/auth/invite'),
        // Role given to the invited account when the request names none
        // (null: no role is assigned).
        'default_role' => 'user',
        'allowed_roles' => ['user', 'admin'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Temporary bans (auth.admin.updateUserById ban_duration)
    |--------------------------------------------------------------------------
    | `users.banned_until`: a banned account is refused at login and on
    | refresh with the code `user_banned`; the ban ends by itself once the
    | date is past (no job). Durations accept Go-style suffixes (30m, 1h,
    | 24h, 7d) or a number of minutes, capped by `max_duration_minutes`.
    */
    'ban' => [
        'max_duration_minutes' => (int) env('AUTH_BAN_MAX_MINUTES', 525600),
    ],

    /*
    |--------------------------------------------------------------------------
    | External providers (Socialite) — extension point
    |--------------------------------------------------------------------------
    | Providers are only exposed when laravel/socialite is installed and the
    | provider is listed here with its credentials in config/services.php.
    */
    'external' => [
        'providers' => array_values(array_filter(explode(',', (string) env('AUTH_EXTERNAL_PROVIDERS', '')))),
        // Providers listed in the administration even without credentials, so an
        // administrator sees what to set: `services.{name}.client_id` reads
        // {NAME}_CLIENT_ID, {NAME}_CLIENT_SECRET and {NAME}_REDIRECT_URI.
        'supported' => array_values(array_filter(explode(',', (string) env(
            'AUTH_EXTERNAL_SUPPORTED',
            'google,github,gitlab,facebook,microsoft,apple,linkedin',
        )))),
        'redirect' => env('AUTH_EXTERNAL_REDIRECT', rtrim((string) env('FRONTEND_URL', 'http://localhost:4200'), '/').'/auth/callback'),
    ],

    /*
    |--------------------------------------------------------------------------
    | WebAuthn (passkeys)
    |--------------------------------------------------------------------------
    | A signed-in account registers passkeys (/auth/v1/passkeys), anybody signs
    | in with one (/auth/v1/passkeys/sign-in), and the same passkeys are the
    | `webauthn` second factor. Off by default; needs web-auth/webauthn-lib.
    |
    | `rp_id`: the domain the passkeys are bound to, the host of the front end
    | or a parent domain of it (never a scheme or a port). Changing it makes
    | every registered passkey unusable.
    | `origins`: the pages allowed to run a ceremony, scheme and port included
    | (comma separated in AUTH_WEBAUTHN_ORIGINS).
    |
    | To plug another implementation of the second factor, bind
    | SupabaseLaravel\Auth\Contracts\WebAuthnFactor in the container.
    */
    'webauthn' => [
        'enabled' => (bool) env('AUTH_WEBAUTHN_ENABLED', false),
        'rp_id' => env('AUTH_WEBAUTHN_RP_ID', parse_url((string) env('FRONTEND_URL', env('APP_URL', 'http://localhost')), PHP_URL_HOST) ?: 'localhost'),
        'rp_name' => env('AUTH_WEBAUTHN_RP_NAME', env('APP_NAME', 'Laravel')),
        'origins' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'AUTH_WEBAUTHN_ORIGINS',
            rtrim((string) env('FRONTEND_URL', env('APP_URL', 'http://localhost')), '/'),
        ))))),
        // A challenge is answered once, within this time.
        'challenge_ttl_seconds' => 300,
        // How long the browser waits for the authenticator.
        'timeout_ms' => 60000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Enterprise single sign-on (signInWithSSO): OpenID Connect and SAML 2.0
    |--------------------------------------------------------------------------
    | An administrator registers the identity providers of an organisation
    | (/auth/v1/admin/sso/providers) with the e-mail domains each one serves;
    | POST /auth/v1/sso sends a person of such a domain to its provider, and
    | the front end trades the `code` it gets back for a session
    | (POST /auth/v1/sso/exchange). Off by default. OpenID Connect needs
    | firebase/php-jwt, SAML needs onelogin/php-saml.
    |
    | `base_url`: the public address of this API, from which the URLs given
    | to the identity providers are built: the OIDC redirect URI
    | {base_url}/auth/v1/sso/callback, the SAML assertion consumer
    | {base_url}/auth/v1/sso/saml/acs/{provider} and the SAML entity id
    | {base_url}/auth/v1/sso/saml/metadata/{provider}. Changing it means
    | registering them again at every provider.
    | `redirect`: the front-end page that receives `?code=` or `?error=`.
    | `redirect_allow_list`: the only origins (with an optional path prefix)
    | a caller may ask to be sent back to instead (comma separated in
    | AUTH_SSO_REDIRECT_URLS).
    | `url`: every URL an administrator supplies and the server fetches must
    | be https and public; `allow_private` lifts the address check for a
    | provider inside the network.
    */
    'sso' => [
        'enabled' => (bool) env('AUTH_SSO_ENABLED', false),
        'base_url' => env('AUTH_SSO_BASE_URL', env('APP_URL', 'http://localhost')),
        'redirect' => env('AUTH_SSO_REDIRECT', rtrim((string) env('FRONTEND_URL', 'http://localhost:4200'), '/').'/auth/sso'),
        'redirect_allow_list' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'AUTH_SSO_REDIRECT_URLS',
            rtrim((string) env('FRONTEND_URL', 'http://localhost:4200'), '/'),
        ))))),
        // Role of an account created at its first sign-in (`auto_provision`
        // of the provider); null: none.
        'default_role' => 'user',
        // A sign-in must come back from the provider within this time.
        'state_ttl_seconds' => 600,
        // The code of the redirect is traded at once by the front end.
        'code_ttl_seconds' => 60,
        // Clock difference tolerated on the dates of an ID token.
        'leeway_seconds' => 60,
        // Discovery document and signing keys of an OIDC provider.
        'discovery_ttl_seconds' => 3600,
        // A JWKS that cannot be refreshed when its time comes is still used
        // for this long; a larger answer than `jwks_max_bytes` is refused.
        'jwks_stale_seconds' => 86400,
        'jwks_max_bytes' => 262144,
        // A key id missing from the cached JWKS of an issuer is looked for in
        // a fresh copy at most once per this many seconds.
        'jwks_refresh_seconds' => 60,
        // Roles a provider can never give to the accounts it creates
        // (its own `default_role` setting), whatever an administrator types.
        'forbidden_default_roles' => ['admin', 'super-admin', 'super_admin', 'superadmin', 'administrator'],
        'http_timeout' => 10,
        'url' => [
            'allow_private' => (bool) env('AUTH_SSO_ALLOW_PRIVATE_URLS', false),
            'resolve_dns' => (bool) env('AUTH_SSO_RESOLVE_DNS', true),
        ],
    ],
];
