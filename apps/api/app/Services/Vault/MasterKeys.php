<?php

declare(strict_types=1);

namespace App\Services\Vault;

use Illuminate\Contracts\Config\Repository as Config;

/**
 * The master keys of the vault and the AEAD (AES-256-GCM, OpenSSL)
 * used to seal a value with a data key and to wrap a data key with a master
 * key. The current key is derived with HKDF from VAULT_KEY or, without it, from
 * APP_KEY; the previous ones (VAULT_PREVIOUS_KEYS, APP_PREVIOUS_KEYS, and the
 * one derived from APP_KEY while VAULT_KEY is set, so that switching to a
 * dedicated key never makes the secrets sealed before unreadable) only
 * serve to unwrap until `vault:rotate-key` re-wrapped everything.
 */
class MasterKeys
{
    private const INFO = 'supabase-laravel/vault/master/v1';

    public function __construct(private readonly Config $config) {}

    /**
     * @return array{id: string, key: string}
     */
    public function current(): array
    {
        $raw = $this->config->get('vault.key');
        $source = is_string($raw) && $raw !== '' ? $raw : (string) $this->config->get('app.key');

        return $this->derive($source);
    }

    /**
     * Current key first, then the previous ones, by id.
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        $keys = [];
        $current = $this->current();
        $keys[$current['id']] = $current['key'];

        $dedicated = $this->config->get('vault.key');
        $appKey = (string) $this->config->get('app.key');
        $sources = is_string($dedicated) && $dedicated !== '' && $appKey !== '' ? [$appKey] : [];

        $sources = array_merge($sources, (array) $this->config->get('vault.previous_keys', []), (array) $this->config->get('app.previous_keys', []));
        foreach ($sources as $source) {
            if (is_string($source) && $source !== '') {
                $derived = $this->derive($source);
                $keys[$derived['id']] ??= $derived['key'];
            }
        }

        return $keys;
    }

    /**
     * Seals a value: a fresh data key encrypts it, the master key wraps the
     * data key. `$aad` binds both to the secret and its version.
     *
     * @return array{ciphertext: string, wrapped_key: string, key_id: string}
     */
    public function seal(string $value, string $aad): array
    {
        $master = $this->current();
        $dataKey = random_bytes(32);

        $sealed = [
            'ciphertext' => $this->encrypt($value, 'v:'.$aad, $dataKey),
            'wrapped_key' => $this->encrypt($dataKey, 'k:'.$aad, $master['key']),
            'key_id' => $master['id'],
        ];

        return $sealed;
    }

    /**
     * @throws VaultException `undecryptable` when no known master key opens it
     */
    public function open(string $ciphertext, string $wrappedKey, string $keyId, string $aad): string
    {
        $keys = $this->all();
        $candidates = isset($keys[$keyId]) ? [$keys[$keyId]] : array_values($keys);

        foreach ($candidates as $candidate) {
            $dataKey = $this->decrypt($wrappedKey, 'k:'.$aad, $candidate);
            if ($dataKey === null) {
                continue;
            }
            $value = $this->decrypt($ciphertext, 'v:'.$aad, $dataKey);
            if ($value !== null) {
                return $value;
            }
        }

        throw new VaultException('undecryptable');
    }

    /**
     * Re-wraps a data key under the current master key (the value stays as is).
     *
     * @return array{wrapped_key: string, key_id: string}|null null when no known key opens it
     */
    public function rewrap(string $wrappedKey, string $keyId, string $aad): ?array
    {
        $keys = $this->all();
        $candidates = isset($keys[$keyId]) ? [$keys[$keyId]] : array_values($keys);

        foreach ($candidates as $candidate) {
            $dataKey = $this->decrypt($wrappedKey, 'k:'.$aad, $candidate);
            if ($dataKey !== null) {
                $master = $this->current();
                $wrapped = $this->encrypt($dataKey, 'k:'.$aad, $master['key']);

                return ['wrapped_key' => $wrapped, 'key_id' => $master['id']];
            }
        }

        return null;
    }

    /**
     * @return array{id: string, key: string}
     */
    private function derive(string $source): array
    {
        if (str_starts_with($source, 'base64:')) {
            $decoded = base64_decode(substr($source, 7), true);
            $source = $decoded !== false ? $decoded : $source;
        }

        $key = hash_hkdf('sha256', $source, 32, self::INFO);

        return ['id' => substr(hash('sha256', $key), 0, 16), 'key' => $key];
    }

    private function encrypt(string $plain, string $aad, string $key): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);

        if ($cipher === false) {
            throw new VaultException('undecryptable', 'Encryption failed.');
        }

        return base64_encode($iv.$tag.$cipher);
    }

    private function decrypt(string $encoded, string $aad, string $key): ?string
    {
        $raw = base64_decode($encoded, true);

        if ($raw === false || strlen($raw) < 28) {
            return null;
        }

        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $aad);

        return $plain === false ? null : $plain;
    }
}
