<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Controllers;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SupabaseLaravel\Auth\Contracts\SecretStore;
use SupabaseLaravel\Auth\Http\Requests\AuthSettingsRequest;
use SupabaseLaravel\Auth\Models\SsoProvider;
use SupabaseLaravel\Auth\Services\AuditLogger;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Services\Sso\OidcClient;
use SupabaseLaravel\Auth\Services\Sso\SamlClient;
use SupabaseLaravel\Auth\Services\Sso\SsoService;
use SupabaseLaravel\Auth\Support\UrlGuard;

/**
 * The identity providers of the single sign-on, for administrators
 * (Supabase: auth.admin SSO providers).
 *
 * - GET    /auth/v1/admin/sso/providers
 * - POST   /auth/v1/admin/sso/providers {type, name, domains, enabled?, config}
 * - GET    /auth/v1/admin/sso/providers/{id}
 * - PUT    /auth/v1/admin/sso/providers/{id}   same body; the type cannot change
 * - DELETE /auth/v1/admin/sso/providers/{id}   the links of the accounts to it go with it
 *
 * A provider decides who signs in for its domains: the same people who may
 * change the auth settings (AuthSettingsRequest), and every write needs a
 * recent authentication. The client secret is written, never read back: it
 * goes to the secret store (SecretStore: the vault of the application when
 * it has one).
 */
class AdminSsoProviderController extends Controller
{
    private const DOMAIN = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    /** Name of a claim of the ID token. */
    private const CLAIM = '/^[A-Za-z0-9_.:\/-]{1,100}$/';

    private const NAME_ID_FORMATS = [
        'urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified',
        'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress',
        'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly UrlGuard $urls,
        private readonly OidcClient $oidc,
        private readonly SamlClient $saml,
        private readonly SecretStore $secrets,
    ) {}

    public function index(AuthSettingsRequest $request): JsonResponse
    {
        return response()->json([
            'providers' => SsoProvider::query()->oldest()->get()->map(fn (SsoProvider $provider): array => $this->payload($provider))->all(),
        ]);
    }

    public function show(AuthSettingsRequest $request, string $id): JsonResponse
    {
        $provider = SsoProvider::query()->find($id);

        return $provider === null ? $this->notFound() : response()->json($this->payload($provider));
    }

    public function store(AuthSettingsRequest $request): JsonResponse
    {
        // The id is made now: the secret store names the client secret after it.
        $provider = new SsoProvider;
        $provider->id = $provider->newUniqueId();
        $provider->fill($this->attributes($request, null, $provider->secretName()));
        $provider->save();

        $this->record(AuditLogger::SSO_PROVIDER_CREATED, $request, $provider);

        return response()->json($this->payload($provider), 201);
    }

    public function update(AuthSettingsRequest $request, string $id): JsonResponse
    {
        $provider = SsoProvider::query()->find($id);

        if ($provider === null) {
            return $this->notFound();
        }

        $provider->fill($this->attributes($request, $provider, $provider->secretName()))->save();

        $this->record(AuditLogger::SSO_PROVIDER_UPDATED, $request, $provider);

        return response()->json($this->payload($provider));
    }

    public function destroy(AuthSettingsRequest $request, string $id): JsonResponse
    {
        $provider = SsoProvider::query()->find($id);

        if ($provider === null) {
            return $this->notFound();
        }

        $stored = $provider->setting(SsoProvider::SECRET);
        $provider->delete();

        if (is_string($stored) && $stored !== '') {
            $this->secrets->forget($stored);
        }

        $this->record(AuditLogger::SSO_PROVIDER_DELETED, $request, $provider);

        return response()->json(['message' => 'Provider removed.', 'id' => $provider->id]);
    }

    /**
     * The validated columns of a provider. Only known settings are kept:
     * the configuration is rebuilt from them, with the defaults.
     *
     * @return array{type: string, name: string, domains: list<string>, enabled: bool, config: array<string, mixed>}
     */
    private function attributes(AuthSettingsRequest $request, ?SsoProvider $existing, string $secretName): array
    {
        if (is_array($request->input('domains'))) {
            $request->merge(['domains' => array_map(
                fn (mixed $domain): mixed => is_string($domain) ? Str::lower(trim($domain)) : $domain,
                array_values($request->input('domains')),
            )]);
        }

        $type = $existing !== null ? $existing->type : $request->input('type');

        $input = $request->validate([
            'type' => $existing !== null ? ['sometimes', Rule::in([$existing->type])] : ['required', Rule::in([SsoProvider::TYPE_OIDC, SsoProvider::TYPE_SAML])],
            'name' => ['required', 'string', 'max:120'],
            'domains' => ['required', 'array', 'min:1', 'max:50'],
            'domains.*' => ['required', 'string', 'distinct', 'regex:'.self::DOMAIN],
            'enabled' => ['sometimes', 'boolean'],
            'config' => ['required', 'array'],
            'config.auto_provision' => ['sometimes', 'boolean'],
            'config.show_on_login' => ['sometimes', 'boolean'],
            // Role of the accounts the provider creates: never an administrator one.
            'config.default_role' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _.-]*$/', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && in_array(Str::lower(trim($value)), SsoService::forbiddenDefaultRoles(), true)) {
                    $fail('An identity provider cannot give an administrator role.');
                }
            }],
        ] + ($type === SsoProvider::TYPE_SAML ? $this->samlRules() : $this->oidcRules($request, $existing)));

        /** @var list<string> $domains */
        $domains = array_values($input['domains']);
        $enabled = (bool) ($input['enabled'] ?? true);

        if ($enabled) {
            $this->assertDomainsFree($domains, $existing);
        }

        /** @var array<string, mixed> $config */
        $config = $input['config'];

        return [
            'type' => (string) $type,
            'name' => (string) $input['name'],
            'domains' => $domains,
            'enabled' => $enabled,
            'config' => [
                'auto_provision' => (bool) ($config['auto_provision'] ?? false),
                'show_on_login' => (bool) ($config['show_on_login'] ?? false),
                'default_role' => is_string($config['default_role'] ?? null) && trim($config['default_role']) !== '' ? trim($config['default_role']) : null,
            ] + ($type === SsoProvider::TYPE_SAML ? $this->samlConfig($config) : $this->oidcConfig($config, $existing, $secretName)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function oidcRules(AuthSettingsRequest $request, ?SsoProvider $existing): array
    {
        if (! OidcClient::available()) {
            throw ValidationException::withMessages(['type' => 'OpenID Connect needs firebase/php-jwt.']);
        }

        // The stored secret is kept when none is sent, but never for
        // another issuer: it would be posted to the token endpoint of
        // whoever the new issuer is.
        $keepsSecret = $existing !== null
            && $existing->clientSecret() !== null
            && $request->input('config.issuer') === $existing->text('issuer');

        return [
            'config.issuer' => ['required', 'string', 'max:2048', $this->fetchable()],
            'config.client_id' => ['required', 'string', 'max:255'],
            'config.client_secret' => [$keepsSecret ? 'sometimes' : 'required', 'string', 'max:2048'],
            'config.scopes' => ['sometimes', 'string', 'max:255', 'regex:/^[\x21\x23-\x5b\x5d-\x7e]+(?: [\x21\x23-\x5b\x5d-\x7e]+)*$/', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! in_array('openid', explode(' ', $value), true)) {
                    $fail('The scopes must include `openid`.');
                }
            }],
            'config.require_verified_email' => ['sometimes', 'boolean'],
            'config.email_claim' => ['sometimes', Rule::in(['email', 'preferred_username', 'upn'])],
            // Which claims of the ID token fill the profile of a new account.
            'config.claims' => ['sometimes', 'array:first_name,last_name'],
            'config.claims.first_name' => ['sometimes', 'nullable', 'string', 'regex:'.self::CLAIM],
            'config.claims.last_name' => ['sometimes', 'nullable', 'string', 'regex:'.self::CLAIM],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function oidcConfig(array $config, ?SsoProvider $existing, string $secretName): array
    {
        $claims = is_array($config['claims'] ?? null) ? $config['claims'] : [];

        return [
            'issuer' => (string) $config['issuer'],
            'client_id' => (string) $config['client_id'],
            SsoProvider::SECRET => isset($config['client_secret'])
                ? $this->secrets->put($secretName, (string) $config['client_secret'])
                : $existing?->setting(SsoProvider::SECRET),
            'scopes' => (string) ($config['scopes'] ?? 'openid email profile'),
            'require_verified_email' => (bool) ($config['require_verified_email'] ?? true),
            'email_claim' => (string) ($config['email_claim'] ?? 'email'),
            'claims' => [
                'first_name' => is_string($claims['first_name'] ?? null) && $claims['first_name'] !== '' ? $claims['first_name'] : 'given_name',
                'last_name' => is_string($claims['last_name'] ?? null) && $claims['last_name'] !== '' ? $claims['last_name'] : 'family_name',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function samlRules(): array
    {
        if (! SamlClient::available()) {
            throw ValidationException::withMessages(['type' => 'SAML needs onelogin/php-saml.']);
        }

        return [
            'config.metadata_url' => ['sometimes', 'nullable', 'string', 'max:2048', $this->fetchable()],
            'config.idp_entity_id' => ['required_without:config.metadata_url', 'string', 'max:1024'],
            // The browser is sent there: never over plain http.
            'config.idp_sso_url' => ['required_without:config.metadata_url', 'string', 'max:2048', 'url:https'],
            'config.idp_certificates' => ['required_without:config.metadata_url', 'array', 'min:1', 'max:5'],
            'config.idp_certificates.*' => ['required', 'string', 'max:16384', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || SamlClient::pem($value) === null) {
                    $fail('This is not an X.509 certificate.');
                }
            }],
            'config.email_attribute' => ['sometimes', 'nullable', 'string', 'max:255'],
            'config.name_id_format' => ['sometimes', Rule::in(self::NAME_ID_FORMATS)],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function samlConfig(array $config): array
    {
        $metadataUrl = is_string($config['metadata_url'] ?? null) && $config['metadata_url'] !== '' ? $config['metadata_url'] : null;

        // With a metadata URL, the document is read now and what it says
        // is stored: nothing is fetched again at sign-in.
        $idp = $metadataUrl !== null ? $this->metadata($metadataUrl) : [
            'idp_entity_id' => (string) $config['idp_entity_id'],
            'idp_sso_url' => (string) $config['idp_sso_url'],
            'idp_certificates' => array_values(array_filter(array_map(
                fn (mixed $certificate): ?string => is_string($certificate) ? SamlClient::pem($certificate) : null,
                (array) $config['idp_certificates'],
            ))),
        ];

        return $idp + [
            'metadata_url' => $metadataUrl,
            'email_attribute' => is_string($config['email_attribute'] ?? null) && $config['email_attribute'] !== '' ? $config['email_attribute'] : null,
            'name_id_format' => (string) ($config['name_id_format'] ?? self::NAME_ID_FORMATS[0]),
        ];
    }

    /**
     * @return array{idp_entity_id: string, idp_sso_url: string, idp_certificates: list<string>}
     */
    private function metadata(string $url): array
    {
        try {
            $response = Http::timeout(max(1, (int) config('supabase-auth.sso.http_timeout', 10)))->withoutRedirecting()->withOptions($this->urls->pinned($url))->get($url);
        } catch (ConnectionException) {
            $response = null;
        }

        $body = $response !== null && $response->successful() ? $response->body() : '';
        $idp = $body === '' || strlen($body) > 1024 * 1024 ? null : $this->saml->fromMetadata($body);

        if ($idp === null || ! str_starts_with(strtolower($idp['idp_sso_url']), 'https://')) {
            throw ValidationException::withMessages(['config.metadata_url' => 'No identity provider metadata (entity id, https sign-on URL, signing certificate) could be read from this URL.']);
        }

        return $idp;
    }

    /**
     * A URL the server will fetch: https, and never an internal address.
     */
    private function fetchable(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $reason = is_string($value) ? $this->urls->reject($value) : 'The URL must be a string.';

            if ($reason !== null) {
                $fail($reason);
            }
        };
    }

    /**
     * A domain is served by one enabled provider: the sign-in could not
     * tell which one to use otherwise.
     *
     * @param  list<string>  $domains
     */
    private function assertDomainsFree(array $domains, ?SsoProvider $existing): void
    {
        $others = SsoProvider::query()
            ->where('enabled', true)
            ->when($existing !== null, fn ($query) => $query->whereKeyNot($existing?->id))
            ->get();

        foreach ($others as $other) {
            $taken = array_values(array_intersect($domains, $other->domains));

            if ($taken !== []) {
                throw ValidationException::withMessages(['domains' => "The domain {$taken[0]} already belongs to another enabled provider."]);
            }
        }
    }

    /**
     * The provider as an administrator sees it, with what the identity
     * provider must be given.
     *
     * @return array<string, mixed>
     */
    private function payload(SsoProvider $provider): array
    {
        return $provider->toPublic() + ['service_provider' => $provider->type === SsoProvider::TYPE_SAML
            ? [
                'entity_id' => $this->saml->entityId($provider),
                'acs_url' => $this->saml->acsUrl($provider),
                'metadata_url' => $this->saml->entityId($provider),
            ]
            : ['redirect_uri' => $this->oidc->redirectUri()]];
    }

    private function record(string $event, AuthSettingsRequest $request, SsoProvider $provider): void
    {
        $sessionId = $request->attributes->get(SessionManager::ATTRIBUTE_SESSION_ID);

        $this->audit->log($event, $request->user(), is_string($sessionId) ? $sessionId : null, ['provider_id' => $provider->id, 'type' => $provider->type], $request);
    }

    private function notFound(): JsonResponse
    {
        return $this->error(__('query.no_results'), 'not_found', 404);
    }
}
