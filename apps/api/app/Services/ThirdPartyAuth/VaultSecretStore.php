<?php

declare(strict_types=1);

namespace App\Services\ThirdPartyAuth;

use App\Services\Vault\Vault;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use SupabaseLaravel\Auth\Contracts\SecretStore;
use Throwable;

/**
 * The secret store of packages/auth in this application: the client secret
 * of an OpenID Connect provider goes to the vault (Studio > Coffre de
 * secrets), and the provider keeps a `vault:` reference to it. A value
 * stored before the vault existed (encrypted in place with the application
 * key) is still read.
 */
class VaultSecretStore implements SecretStore
{
    public function __construct(private readonly Vault $vault) {}

    public function put(string $name, string $value): string
    {
        $user = auth()->id();

        $this->vault->put($name, $value, 'Client secret of a single sign-on provider (OpenID Connect).', is_int($user) ? $user : null, is_int($user) ? (string) $user : 'system');

        return Vault::reference($name);
    }

    public function get(string $stored): ?string
    {
        if (Vault::isReference($stored)) {
            return $this->vault->get(Vault::nameFromReference($stored), 'auth-sso');
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return null;
        }
    }

    public function forget(string $stored): void
    {
        if (! Vault::isReference($stored)) {
            return;
        }

        try {
            $user = auth()->id();
            $this->vault->delete(Vault::nameFromReference($stored), is_int($user) ? $user : null);
        } catch (Throwable) {
            // The provider is gone either way: an orphan secret stays listed in the vault.
        }
    }
}
