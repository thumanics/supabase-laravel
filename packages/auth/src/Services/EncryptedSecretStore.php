<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use SupabaseLaravel\Auth\Contracts\SecretStore;

/**
 * The secret store of the package alone: the value is encrypted with the
 * application key and kept where the package puts it. Null when the key
 * changed since.
 */
class EncryptedSecretStore implements SecretStore
{
    public function put(string $name, string $value): string
    {
        return Crypt::encryptString($value);
    }

    public function get(string $stored): ?string
    {
        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return null;
        }
    }

    public function forget(string $stored): void {}
}
