<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Contracts\SecretStore;

/**
 * An identity provider of the organisation (Okta, Entra ID, Google
 * Workspace...). `config` holds the protocol settings; the OIDC client
 * secret is kept by the secret store (SecretStore: encrypted in place, or a
 * reference to the vault of the application) and never leaves the server.
 *
 * @property string $id
 * @property string $type
 * @property string $name
 * @property list<string> $domains
 * @property bool $enabled
 * @property array<string, mixed> $config
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class SsoProvider extends Model
{
    use HasUuids;

    public const TYPE_OIDC = 'oidc';

    public const TYPE_SAML = 'saml';

    /** Key of `config` that is stored encrypted. */
    public const SECRET = 'client_secret';

    protected $table = 'auth_sso_providers';

    protected $guarded = [];

    protected $hidden = ['config'];

    protected function casts(): array
    {
        return [
            'domains' => 'array',
            'enabled' => 'boolean',
            'config' => 'array',
        ];
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    public function text(string $key, string $default = ''): string
    {
        $value = $this->setting($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    public function autoProvision(): bool
    {
        return $this->setting('auto_provision') === true;
    }

    /**
     * The client secret in clear, for the token endpoint only. Null when
     * none is stored or it cannot be read back (SecretStore).
     */
    public function clientSecret(): ?string
    {
        $stored = $this->setting(self::SECRET);

        if (! is_string($stored) || $stored === '') {
            return null;
        }

        return app(SecretStore::class)->get($stored);
    }

    /** Name of the client secret in the secret store. */
    public function secretName(): string
    {
        return 'auth-sso.'.$this->id.'.client-secret';
    }

    /** Whether the login page offers a "Sign in with ..." button for it. */
    public function showOnLogin(): bool
    {
        return $this->setting('show_on_login') === true;
    }

    /**
     * Whether the provider may vouch for this address: only the domains an
     * administrator gave it, whatever else it asserts.
     */
    public function allowsEmail(string $email): bool
    {
        $domain = Str::lower(Str::afterLast($email, '@'));

        return str_contains($email, '@') && $domain !== '' && in_array($domain, $this->domains, true);
    }

    /**
     * What an administrator sees: the settings without the secret.
     *
     * @return array<string, mixed>
     */
    public function toPublic(): array
    {
        $config = $this->config;
        $hasSecret = isset($config[self::SECRET]) && $config[self::SECRET] !== '';
        unset($config[self::SECRET]);

        if ($this->type === self::TYPE_OIDC) {
            $config['has_client_secret'] = $hasSecret;
        }

        return [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'domains' => $this->domains,
            'enabled' => $this->enabled,
            'config' => $config,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
