<?php

declare(strict_types=1);

namespace App\Services\ThirdPartyAuth;

use App\Models\ThirdPartyIssuer;
use App\Services\Tokens\AccessTokenEmbeds;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use SupabaseLaravel\Auth\Exceptions\SsoException;
use SupabaseLaravel\Auth\Services\KeyManager;
use SupabaseLaravel\Auth\Services\Sso\JwksKeys;
use Throwable;

/**
 * Third-party authentication (Supabase: Third-Party Auth). Verifies the
 * token of a request against the issuers an administrator trusts and, when
 * it holds, returns who the request speaks for.
 *
 * A token is only looked at on the surfaces of config
 * third-party-auth.surfaces (Data API, storage), and there an issuer only
 * reaches what an administrator opened to it: the tables listed for it
 * (embedded relations included; never the RPC functions, the OpenAPI
 * document or the administration endpoints) and the storage when allowed.
 * Nothing is opened by default: the existing row policies of the
 * application were written for accounts, and `authenticated` reads its
 * reference tables. A token must be signed with an
 * asymmetric algorithm (RS256 or ES256: `none` and the HS family are never
 * accepted, whatever the header says), by a key of the JWKS of the issuer
 * its `iss` names exactly; `jku`, `x5u` and an embedded `jwk` are ignored.
 * `exp` and an audience of the issuer are required. The JWKS is fetched
 * through the URL guard of the auth package and cached; an unknown key id
 * refreshes it at most once per window (JwksKeys).
 */
class ThirdPartyTokens
{
    /** Configurations whose `admin_roles` name administrators, beside `rest`. */
    private const ADMIN_ROLE_CONFIGS = ['supabase-storage', 'supabase-auth', 'cron', 'vector', 'webhooks', 'realtime'];

    public function __construct(
        private readonly JwksKeys $jwks,
        private readonly AccessTokenEmbeds $embeds,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * Whether a third-party token may authenticate this request at all.
     */
    public function accepts(Request $request): bool
    {
        return $this->surface($request) !== null;
    }

    /**
     * The surface a request is on (`rest`, `storage`), or null when a
     * third-party token is no credential there.
     */
    public function surface(Request $request): ?string
    {
        if (! (bool) config('third-party-auth.enabled', true) || ! JwksKeys::available()) {
            return null;
        }

        foreach ($this->prefixes() as $surface => $prefix) {
            if ($prefix !== '' && $request->is($prefix, $prefix.'/*')) {
                return $surface;
            }
        }

        return null;
    }

    /**
     * Whether the issuer was opened to what the request asks for.
     */
    public function opened(ThirdPartyIssuer $issuer, Request $request): bool
    {
        $surface = $this->surface($request);

        if ($surface === 'storage') {
            return $issuer->storage;
        }

        if ($surface !== 'rest') {
            return false;
        }

        // /rest/v1/{table}: the first segment after the prefix. The document
        // of the API, the RPC functions and the administration endpoints
        // are not tables.
        $rest = trim(substr(trim($request->path(), '/'), strlen($this->prefixes()['rest'])), '/');
        $table = explode('/', $rest)[0];

        if ($table === '' || in_array($table, ['rpc', 'admin'], true) || str_contains($rest, '/') || ! in_array($table, $issuer->tables, true)) {
            return false;
        }

        // A relation embedded in the answer is another table: it must be opened too.
        return $this->embeds->staysWithin($request, $table, $issuer->tables);
    }

    /**
     * @return array<string, string> surface => path prefix
     */
    private function prefixes(): array
    {
        $prefixes = [
            'rest' => trim((string) config('rest.prefix', 'rest/v1'), '/'),
            'storage' => trim((string) config('supabase-storage.routes.prefix', 'storage/v1'), '/'),
        ];

        return array_filter($prefixes, fn (string $surface): bool => in_array($surface, (array) config('third-party-auth.surfaces', []), true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * The caller a token speaks for, or null when it is not a valid token
     * of a trusted issuer. With a request, the issuer must also have been
     * opened to what it asks for.
     */
    public function resolve(string $token, ?Request $request = null): ?ThirdPartyUser
    {
        if (strlen($token) > (int) config('third-party-auth.max_token_bytes', 16384)) {
            return null;
        }

        $segments = explode('.', $token);

        if (count($segments) !== 3) {
            return null;
        }

        $header = json_decode((string) KeyManager::base64urlDecode($segments[0]), true);
        $unverified = json_decode((string) KeyManager::base64urlDecode($segments[1]), true);
        $algorithm = is_array($header) ? ($header['alg'] ?? null) : null;

        // Before anything is fetched: an algorithm that is not asymmetric
        // (`none`, HS256...) is refused here, never negotiated.
        if (! is_array($header) || ! is_array($unverified) || ! is_string($algorithm) || ! isset(JwksKeys::ALGORITHMS[$algorithm])) {
            return null;
        }

        $issuer = $this->issuer($unverified['iss'] ?? null);

        if ($issuer === null || ($request !== null && ! $this->opened($issuer, $request))) {
            return null;
        }

        $kid = is_string($header['kid'] ?? null) ? $header['kid'] : null;

        try {
            $key = $this->jwks->key($issuer->jwks_url, $algorithm, $kid);
        } catch (SsoException $exception) {
            $this->log->warning('third-party auth: the JWKS could not be read', ['issuer_id' => $issuer->id, 'reason' => $exception->reason, 'detail' => $exception->detail]);

            return null;
        }

        if ($key === null) {
            return null;
        }

        // The leeway of the library is a static shared with every other
        // user of it in the process: it is put back whatever happens.
        $previous = JWT::$leeway;
        JWT::$leeway = max(0, (int) config('third-party-auth.leeway_seconds', 30));

        try {
            // Signature (with the algorithm of the key, not of the header),
            // `exp`, `nbf` and an `iat` in the future.
            $claims = json_decode((string) json_encode(JWT::decode($token, $key)), true);
        } catch (Throwable) {
            return null;
        } finally {
            JWT::$leeway = $previous;
        }

        if (! is_array($claims) || ($claims['iss'] ?? null) !== $issuer->issuer || ! is_numeric($claims['exp'] ?? null)) {
            return null;
        }

        $audiences = is_array($claims['aud'] ?? null) ? $claims['aud'] : [$claims['aud'] ?? null];

        if ($issuer->audiences === [] || array_intersect($issuer->audiences, array_filter($audiences, 'is_string')) === []) {
            return null;
        }

        $subject = $claims[$issuer->claimName('sub', 'sub')] ?? null;
        $subject = is_int($subject) ? (string) $subject : $subject;

        if (! is_string($subject) || $subject === '' || strlen($subject) > 255) {
            return null;
        }

        // An address the issuer did not verify is anyone's to claim: not published.
        $email = ($claims['email_verified'] ?? null) === true ? ($claims[$issuer->claimName('email', 'email')] ?? null) : null;

        return ThirdPartyUser::fromToken($issuer, $subject, is_string($email) && $email !== '' ? Str::lower($email) : null, $claims);
    }

    /**
     * Application roles a caller carries: those its token names in the role
     * claim of the issuer, kept only when the administrator allowed them
     * for that issuer and never when they are administrator roles.
     *
     * @return list<string>
     */
    public function roles(ThirdPartyUser $user): array
    {
        $issuer = $user->issuer();
        $claim = $issuer->claimName('role');

        if ($claim === null) {
            return [];
        }

        $value = $user->tokenClaims()[$claim] ?? null;
        $named = array_values(array_filter(is_array($value) ? $value : [$value], 'is_string'));
        $forbidden = self::forbiddenRoles();

        return array_values(array_unique(array_filter(
            $named,
            fn (string $role): bool => in_array($role, $issuer->allowed_roles, true) && ! in_array(Str::lower($role), $forbidden, true),
        )));
    }

    /**
     * Roles no third-party token ever gets (lower case).
     *
     * @return list<string>
     */
    public static function forbiddenRoles(): array
    {
        return array_values(array_unique(array_map(
            fn (mixed $role): string => Str::lower((string) $role),
            [
                ...(array) config('third-party-auth.forbidden_roles', ['admin']),
                ...(array) config('rest.admin_roles', ['admin']),
                ...array_merge(...array_map(fn (string $key): array => array_values((array) config($key.'.admin_roles', [])), self::ADMIN_ROLE_CONFIGS)),
            ],
        )));
    }

    /**
     * The enabled issuer whose `iss` is exactly this one. Never the issuer
     * of this very application: its tokens have their own guard.
     */
    private function issuer(mixed $iss): ?ThirdPartyIssuer
    {
        if (! is_string($iss) || $iss === '' || strlen($iss) > 2048 || $iss === config('supabase-auth.jwt.issuer')) {
            return null;
        }

        return ThirdPartyIssuer::query()->where('issuer', $iss)->where('enabled', true)->first();
    }
}
