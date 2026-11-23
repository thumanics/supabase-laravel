<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\ThirdPartyIssuer;
use App\Services\ThirdPartyAuth\ThirdPartyTokens;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use SupabaseLaravel\Auth\Services\Sso\JwksKeys;
use SupabaseLaravel\Auth\Support\UrlGuard;

/**
 * Studio > Fournisseurs d'identité > Jetons tiers (administrators, never
 * with a token): the token issuers the Data API and the storage trust.
 *
 * - GET    /api/studio/identity-providers/issuers
 * - POST   /api/studio/identity-providers/issuers        {name, issuer, jwks_url, audiences[], claims{sub,email,role}, allowed_roles[], tables[], storage, enabled}
 * - PUT    /api/studio/identity-providers/issuers/{id}   same body
 * - DELETE /api/studio/identity-providers/issuers/{id}
 *
 * Whoever adds an issuer decides whose tokens the API accepts: every write
 * needs a recent authentication and is logged. An issuer can never give an
 * administrator role, and can never be this application itself. It reaches
 * nothing until it is opened to tables of the Data API (`tables`) or to the
 * storage (`storage`).
 */
class ThirdPartyIssuersController extends Controller
{
    /** Name of a claim of the token. */
    private const CLAIM = '/^[A-Za-z0-9_.:\/-]{1,100}$/';

    public function __construct(
        private readonly UrlGuard $urls,
        private readonly JwksKeys $jwks,
    ) {}

    public function index(): JsonResponse
    {
        return new JsonResponse(['data' => [
            'issuers' => ThirdPartyIssuer::query()->orderBy('name')->get()->map(fn (ThirdPartyIssuer $issuer): array => $this->present($issuer))->all(),
            'meta' => [
                'enabled' => (bool) config('third-party-auth.enabled', true) && JwksKeys::available(),
                'surfaces' => array_values((array) config('third-party-auth.surfaces', [])),
                'algorithms' => array_keys(JwksKeys::ALGORITHMS),
                'forbidden_roles' => ThirdPartyTokens::forbiddenRoles(),
                'tables' => array_map('strval', array_keys((array) config('rest.resources', []))),
            ],
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $issuer = new ThirdPartyIssuer($this->attributes($request, null));
        $issuer->updated_by = $this->actor($request);
        $issuer->save();

        $this->record($request, 'third_party_issuer.created', $issuer);

        return new JsonResponse(['data' => $this->present($issuer)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $issuer = ThirdPartyIssuer::query()->findOrFail($id);
        $previous = $issuer->jwks_url;

        $issuer->fill($this->attributes($request, $issuer));
        $issuer->updated_by = $this->actor($request);
        $issuer->save();

        // Keys cached for the former address say nothing about the new one.
        $this->jwks->forget($previous);
        $this->jwks->forget($issuer->jwks_url);

        $this->record($request, 'third_party_issuer.updated', $issuer);

        return new JsonResponse(['data' => $this->present($issuer)]);
    }

    public function destroy(Request $request, string $id): Response
    {
        $issuer = ThirdPartyIssuer::query()->findOrFail($id);

        $this->record($request, 'third_party_issuer.deleted', $issuer);
        $issuer->delete();
        $this->jwks->forget($issuer->jwks_url);

        return response()->noContent();
    }

    /**
     * @return array{name: string, issuer: string, jwks_url: string, audiences: list<string>, claims: array{sub: string, email: ?string, role: ?string}, allowed_roles: list<string>, tables: list<string>, storage: bool, enabled: bool}
     */
    private function attributes(Request $request, ?ThirdPartyIssuer $existing): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            // Compared to `iss` byte for byte: no space, no control character.
            'issuer' => ['required', 'string', 'max:2048', 'regex:/^[\x21-\x7e]+$/', Rule::unique('auth_third_party_issuers', 'issuer')->ignore($existing?->id), function (string $attribute, mixed $value, Closure $fail): void {
                if ($value === config('supabase-auth.jwt.issuer')) {
                    $fail(__('studio.third_party_issuer_local'));
                }
            }],
            'jwks_url' => ['required', 'string', 'max:2048', function (string $attribute, mixed $value, Closure $fail): void {
                $reason = is_string($value) ? $this->urls->reject($value) : 'The URL must be a string.';

                if ($reason !== null) {
                    $fail(__('studio.third_party_issuer_url', ['reason' => $reason]));
                }
            }],
            'audiences' => ['required', 'array', 'min:1', 'max:10'],
            'audiences.*' => ['required', 'string', 'distinct', 'max:255'],
            'claims' => ['sometimes', 'array:sub,email,role'],
            'claims.sub' => ['sometimes', 'nullable', 'string', 'regex:'.self::CLAIM],
            'claims.email' => ['sometimes', 'nullable', 'string', 'regex:'.self::CLAIM],
            'claims.role' => ['sometimes', 'nullable', 'string', 'regex:'.self::CLAIM],
            'allowed_roles' => ['sometimes', 'array', 'max:20'],
            'allowed_roles.*' => ['required', 'string', 'distinct', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _.-]*$/', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && in_array(Str::lower($value), ThirdPartyTokens::forbiddenRoles(), true)) {
                    $fail(__('studio.third_party_issuer_role'));
                }
            }],
            // What the tokens of the issuer may reach: nothing unless listed here.
            'tables' => ['sometimes', 'array', 'max:100'],
            'tables.*' => ['required', 'string', 'distinct', Rule::in(array_map('strval', array_keys((array) config('rest.resources', []))))],
            'storage' => ['sometimes', 'boolean'],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        $claims = is_array($data['claims'] ?? null) ? $data['claims'] : [];
        $claim = fn (string $field, ?string $default): ?string => is_string($claims[$field] ?? null) && $claims[$field] !== '' ? $claims[$field] : $default;

        return [
            'name' => trim(strip_tags((string) $data['name'])),
            'issuer' => (string) $data['issuer'],
            'jwks_url' => (string) $data['jwks_url'],
            'audiences' => array_values(array_map('strval', (array) $data['audiences'])),
            'claims' => ['sub' => (string) $claim('sub', 'sub'), 'email' => $claim('email', 'email'), 'role' => $claim('role', null)],
            'allowed_roles' => array_values(array_map('strval', (array) ($data['allowed_roles'] ?? []))),
            'tables' => array_values(array_map('strval', (array) ($data['tables'] ?? []))),
            'storage' => (bool) ($data['storage'] ?? false),
            'enabled' => (bool) ($data['enabled'] ?? true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ThirdPartyIssuer $issuer): array
    {
        return [
            'id' => $issuer->id,
            'name' => $issuer->name,
            'issuer' => $issuer->issuer,
            'jwks_url' => $issuer->jwks_url,
            'audiences' => $issuer->audiences,
            'claims' => $issuer->claims,
            'allowed_roles' => $issuer->allowed_roles,
            'tables' => $issuer->tables,
            'storage' => $issuer->storage,
            'enabled' => $issuer->enabled,
            'created_at' => $issuer->created_at?->toIso8601String(),
            'updated_at' => $issuer->updated_at?->toIso8601String(),
        ];
    }

    private function actor(Request $request): ?int
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_numeric($id) ? (int) $id : null;
    }

    private function record(Request $request, string $event, ThirdPartyIssuer $issuer): void
    {
        activity('security')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties([
                'issuer_id' => $issuer->id,
                'name' => $issuer->name,
                'issuer' => $issuer->issuer,
                'jwks_url' => preg_split('/[?#]/', $issuer->jwks_url, 2)[0],
                'audiences' => $issuer->audiences,
                'allowed_roles' => $issuer->allowed_roles,
                'tables' => $issuer->tables,
                'storage' => $issuer->storage,
                'enabled' => $issuer->enabled,
                'ip' => $request->ip(),
            ])
            ->log('studio identity providers');
    }
}
