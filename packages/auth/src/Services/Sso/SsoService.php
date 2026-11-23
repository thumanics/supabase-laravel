<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Sso;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Events\CreatingUser;
use SupabaseLaravel\Auth\Exceptions\SsoException;
use SupabaseLaravel\Auth\Models\Identity;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Models\RecoveryCode;
use SupabaseLaravel\Auth\Models\SsoProvider;
use SupabaseLaravel\Auth\Models\WebAuthnCredential;
use SupabaseLaravel\Auth\Services\InvitationService;
use SupabaseLaravel\Auth\Services\KeyManager;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\Users;

/**
 * What OpenID Connect and SAML share in a single sign-on (Supabase:
 * signInWithSSO): which provider serves a domain, the sign-in in progress
 * (kept server side and bound to the browser that started it), where the
 * browser may be sent back, which account an asserted identity opens, and
 * the single-use code the front end trades for a session.
 */
class SsoService
{
    /**
     * HttpOnly cookie holding a secret of the browser that started the
     * sign-in. Only that browser can finish it and redeem the code, so a
     * link prepared by somebody else never signs a victim into the account
     * of the attacker (login CSRF).
     */
    public const COOKIE = 'sso_state';

    private const STATE_PREFIX = 'supabase-auth:sso-state:';

    private const CODE_PREFIX = 'supabase-auth:sso-code:';

    public function __construct(
        private readonly SessionManager $sessions,
        private readonly InvitationService $invitations,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('supabase-auth.sso.enabled', false);
    }

    /**
     * Public URL of an endpoint of this API, as the identity providers are
     * told it. Built from the configuration, never from the request, so it
     * cannot move with a Host header.
     */
    public function endpoint(string $path): string
    {
        $base = rtrim((string) (config('supabase-auth.sso.base_url') ?: config('app.url')), '/');
        $prefix = trim((string) config('supabase-auth.routes.prefix', 'auth/v1'), '/');

        return $base.'/'.$prefix.'/'.ltrim($path, '/');
    }

    public function find(?string $id, ?string $domain): ?SsoProvider
    {
        $query = SsoProvider::query()->where('enabled', true);

        if ($id !== null) {
            return Str::isUuid($id) ? $query->whereKey($id)->first() : null;
        }

        $domain = Str::lower(trim((string) $domain));

        return $domain === '' ? null : $query->whereJsonContains('domains', $domain)->oldest()->first();
    }

    /**
     * Where the browser goes after the sign-in: the default page, or the
     * requested one when its origin (and path prefix, if the entry has one)
     * is on the allow-list. Null: refused.
     */
    public function redirectTarget(?string $requested): ?string
    {
        if ($requested === null || $requested === '') {
            return (string) config('supabase-auth.sso.redirect');
        }

        // Control characters, spaces and backslashes are how a URL means one
        // thing to parse_url() and another to a browser.
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $requested) === 1) {
            return null;
        }

        $target = $this->origin($requested);

        if ($target === null || str_contains($target['path'], '..') || stripos($target['path'], '%2e') !== false) {
            return null;
        }

        foreach ((array) config('supabase-auth.sso.redirect_allow_list', []) as $entry) {
            $allowed = is_string($entry) ? $this->origin($entry) : null;

            if ($allowed === null || $allowed['origin'] !== $target['origin']) {
                continue;
            }

            $prefix = rtrim($allowed['path'], '/');

            if ($prefix === '' || $target['path'] === $prefix || str_starts_with($target['path'], $prefix.'/')) {
                return $requested;
            }
        }

        return null;
    }

    /**
     * Starts a sign-in: what the callback needs is kept `state_ttl_seconds`
     * under the hash of `state`, with the hash of the browser secret.
     *
     * @param  array<string, mixed>  $extra
     * @return array{state: string, binding: string}
     */
    public function begin(SsoProvider $provider, string $redirectTo, array $extra = []): array
    {
        $state = KeyManager::base64url(random_bytes(32));
        $binding = KeyManager::base64url(random_bytes(32));

        Cache::put(self::STATE_PREFIX.hash('sha256', $state), $extra + [
            'provider_id' => $provider->id,
            'redirect_to' => $redirectTo,
            'binding' => hash('sha256', $binding),
        ], now()->addSeconds($this->stateTtl()));

        return ['state' => $state, 'binding' => $binding];
    }

    /**
     * Adds to a sign-in in progress what is only known once the request to
     * the provider is built (the id of a SAML request).
     *
     * @param  array<string, mixed>  $extra
     */
    public function amend(string $state, array $extra): void
    {
        $key = self::STATE_PREFIX.hash('sha256', $state);
        $record = Cache::get($key);

        if (is_array($record)) {
            Cache::put($key, $extra + $record, now()->addSeconds($this->stateTtl()));
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function peek(string $state): ?array
    {
        $record = $state === '' ? null : Cache::get(self::STATE_PREFIX.hash('sha256', $state));

        return is_array($record) ? $record : null;
    }

    /**
     * A state is answered once.
     *
     * @return array<string, mixed>|null
     */
    public function pull(string $state): ?array
    {
        $record = $state === '' ? null : Cache::pull(self::STATE_PREFIX.hash('sha256', $state));

        return is_array($record) ? $record : null;
    }

    /**
     * Whether the request comes from the browser that started the sign-in.
     *
     * @param  array<string, mixed>  $record
     */
    public function boundTo(array $record, mixed $cookie): bool
    {
        return is_string($cookie) && $cookie !== ''
            && is_string($record['binding'] ?? null)
            && hash_equals($record['binding'], hash('sha256', $cookie));
    }

    /**
     * The code the front end receives in the redirect, instead of tokens:
     * single use, short lived, and only good with the browser secret.
     */
    public function issueCode(Authenticatable $user, SsoProvider $provider, string $bindingHash): string
    {
        $code = KeyManager::base64url(random_bytes(32));

        Cache::put(self::CODE_PREFIX.hash('sha256', $code), [
            'user_id' => $user->getAuthIdentifier(),
            'provider_id' => $provider->id,
            'binding' => $bindingHash,
        ], now()->addSeconds(max(10, (int) config('supabase-auth.sso.code_ttl_seconds', 60))));

        return $code;
    }

    /**
     * Spends a code. Presented without the browser secret it is refused
     * and left to the browser it was issued to.
     *
     * @return array{user_id: int|string, provider_id: string}|null
     */
    public function redeem(string $code, mixed $cookie): ?array
    {
        $key = self::CODE_PREFIX.hash('sha256', $code);
        $record = $code === '' ? null : Cache::get($key);

        if (! is_array($record) || ! $this->boundTo($record, $cookie)) {
            return null;
        }

        // pull() is what makes it single use: of two simultaneous
        // exchanges only one gets the record.
        $record = Cache::pull($key);

        if (! is_array($record) || ! isset($record['user_id'], $record['provider_id'])) {
            return null;
        }

        return ['user_id' => $record['user_id'], 'provider_id' => (string) $record['provider_id']];
    }

    /**
     * The account an identity asserted by a provider opens.
     *
     * `$emailVerified` says whether the provider vouches for the address
     * (the `email_verified` claim of OpenID Connect; a signed SAML assertion
     * of the organisation's own provider is taken at its word). An existing
     * account is linked to a new identity on a verified address only,
     * whatever the provider is otherwise allowed to assert.
     *
     * @param  array{first_name?: ?string, last_name?: ?string}  $profile
     *
     * @throws SsoException
     */
    public function account(SsoProvider $provider, string $subject, string $email, array $profile = [], bool $emailVerified = true): Authenticatable
    {
        $email = Str::lower(trim($email));

        if ($subject === '' || strlen($subject) > 255) {
            throw new SsoException('invalid_identity', detail: 'The subject is empty or longer than 255 characters.');
        }

        // Checked at every sign-in, known subject or not: a provider only
        // speaks for the domains an administrator gave it.
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || ! $provider->allowsEmail($email)) {
            throw new SsoException('email_domain_not_allowed', 'This e-mail address is not served by the provider.', 403);
        }

        try {
            $user = $this->resolve($provider, $subject, $email, $profile, $emailVerified);
        } catch (UniqueConstraintViolationException) {
            // Two first sign-ins of the same person at once: the other one
            // created the account or the link, which is now found.
            $user = $this->resolve($provider, $subject, $email, $profile, $emailVerified);
        }

        if (! empty($user->is_blocked)) {
            throw new SsoException('user_blocked', (string) __('auth.login_failed'), 403);
        }

        if (AccountBan::isBanned($user)) {
            throw new SsoException('user_banned', AccountBan::refusal($user)['message'], 403);
        }

        Identity::query()
            ->where('provider_id', $provider->id)
            ->where('subject', $subject)
            ->update(['last_sign_in_at' => now()]);

        return $user;
    }

    /**
     * @param  array{first_name?: ?string, last_name?: ?string}  $profile
     */
    private function resolve(SsoProvider $provider, string $subject, string $email, array $profile, bool $emailVerified): Authenticatable
    {
        $identity = Identity::query()->where('provider_id', $provider->id)->where('subject', $subject)->first();

        if ($identity !== null) {
            $user = Users::provider()->retrieveById($identity->user_id);

            if ($user !== null) {
                return $user;
            }
        }

        $user = $this->findByEmail($email);

        if ($user !== null) {
            // An address nobody vouches for must never open somebody's account.
            if (! $emailVerified) {
                throw new SsoException('email_not_verified', 'The provider does not vouch for this e-mail address.', 403);
            }

            $this->claim($user);
            Identity::query()->create(['user_id' => $user->getAuthIdentifier(), 'provider_id' => $provider->id, 'subject' => $subject]);

            return $user;
        }

        if (! $provider->autoProvision()) {
            throw new SsoException('user_not_found', 'No account exists for this e-mail address.', 403);
        }

        return DB::transaction(function () use ($provider, $subject, $email, $profile, $emailVerified): Authenticatable {
            $user = $this->create($provider, $email, $profile, $emailVerified);
            Identity::query()->create(['user_id' => $user->getAuthIdentifier(), 'provider_id' => $provider->id, 'subject' => $subject]);

            return $user;
        });
    }

    /**
     * An existing account whose e-mail was never proven may have been
     * opened by somebody else in the name of the person now signing in:
     * that person keeps the account, the password and the sessions of
     * whoever created it are dropped.
     */
    private function claim(Authenticatable $user): void
    {
        if (! $user instanceof Model || $user->getAttribute('email_verified_at') !== null) {
            return;
        }

        $user->forceFill([
            'email_verified_at' => now(),
            'password' => Hash::make(KeyManager::base64url(random_bytes(32))),
            'phone_verified_at' => null,
        ])->save();

        // Everything else that signs in on its own or answers a second
        // factor was enrolled by whoever opened the account: a passkey or a
        // verified phone left behind would let them back in.
        $id = $user->getAuthIdentifier();
        WebAuthnCredential::query()->where('user_id', $id)->delete();
        MfaFactor::query()->where('user_id', $id)->delete();
        RecoveryCode::query()->where('user_id', $id)->delete();

        if (method_exists($user, 'toggleOtp')) {
            $user->toggleOtp(false);
        }

        $this->invitations->forgetPendingLinks($user);
        $this->sessions->revokeAll($user, null, 'sso_linked');
    }

    /**
     * Case-insensitive, like the invitations: PostgreSQL compares
     * `users.email` with the case.
     */
    private function findByEmail(string $email): ?Authenticatable
    {
        $provider = Users::provider();

        if (! $provider instanceof EloquentUserProvider) {
            return $provider->retrieveByCredentials(['email' => $email]);
        }

        $user = $provider->createModel()->newQuery()->whereRaw('lower(email) = ?', [$email])->first();

        return $user instanceof Authenticatable ? $user : null;
    }

    /**
     * Just-in-time account: an e-mail marked verified when the provider
     * vouches for it, a password nobody knows, the default role of the
     * provider (else the one of the configuration).
     *
     * @param  array{first_name?: ?string, last_name?: ?string}  $profile
     */
    private function create(SsoProvider $ssoProvider, string $email, array $profile, bool $emailVerified): Authenticatable
    {
        $provider = Users::provider();

        if (! $provider instanceof EloquentUserProvider) {
            throw new SsoException('user_not_found', 'No account exists for this e-mail address.', 403, 'Just-in-time accounts need an Eloquent user provider.');
        }

        // The application may refuse the account (its "before user created" hook).
        $creating = new CreatingUser($email, 'sso', array_filter([
            'first_name' => $profile['first_name'] ?? null,
            'last_name' => $profile['last_name'] ?? null,
        ]));
        event($creating);

        if ($creating->refusal !== null) {
            throw new SsoException('signup_refused', mb_substr($creating->refusal, 0, 300), 403);
        }

        $model = $provider->createModel();

        $model->forceFill([
            'email' => $email,
            'first_name' => Str::limit(trim((string) ($profile['first_name'] ?? '')), 50, '') ?: (string) Str::before($email, '@'),
            'last_name' => Str::limit(trim((string) ($profile['last_name'] ?? '')), 50, ''),
            'password' => Hash::make(KeyManager::base64url(random_bytes(32))),
            'email_verified_at' => $emailVerified ? now() : null,
        ]);

        if (in_array('uuid', $model->getFillable(), true)) {
            $model->setAttribute('uuid', (string) Str::uuid());
        }

        $model->save();

        $role = $ssoProvider->text('default_role', (string) config('supabase-auth.sso.default_role'));

        // Never an administrator role, even from a row written by hand.
        if (in_array(Str::lower($role), self::forbiddenDefaultRoles(), true)) {
            $role = (string) config('supabase-auth.sso.default_role');
        }

        if ($role !== '' && method_exists($model, 'syncRoles')) {
            $model->syncRoles([$role]);
        }

        return $model;
    }

    /**
     * Roles a just-in-time account is never given (lower case).
     *
     * @return list<string>
     */
    public static function forbiddenDefaultRoles(): array
    {
        return array_values(array_map(
            fn (mixed $role): string => Str::lower((string) $role),
            (array) config('supabase-auth.sso.forbidden_default_roles', ['admin', 'super-admin', 'super_admin', 'superadmin', 'administrator']),
        ));
    }

    /**
     * @return array{origin: string, path: string}|null
     */
    private function origin(string $url): ?array
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return ['origin' => $scheme.'://'.strtolower($parts['host']).':'.$port, 'path' => $parts['path'] ?? ''];
    }

    private function stateTtl(): int
    {
        return max(60, (int) config('supabase-auth.sso.state_ttl_seconds', 600));
    }
}
