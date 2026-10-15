<?php

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Have I Been Pwned "range" API with k-anonymity: only the first five
 * characters of the SHA-1 leave the server; the rest is compared locally.
 */
class Hibp
{
    public function enabled(): bool
    {
        return (bool) config('supabase-auth.hibp.enabled', true);
    }

    /**
     * True when the password appears in a known breach. Network failures
     * follow `hibp.fail_closed` (compromised) or are logged and ignored.
     */
    public function isCompromised(string $password): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $sha1 = strtoupper(sha1($password));
        $prefix = substr($sha1, 0, 5);
        $suffix = substr($sha1, 5);

        try {
            $response = Http::withHeaders(['Add-Padding' => 'true'])
                ->timeout((int) config('supabase-auth.hibp.timeout_seconds', 3))
                ->get(rtrim((string) config('supabase-auth.hibp.endpoint'), '/').'/'.$prefix);

            if (! $response->successful()) {
                throw new ConnectionException('HIBP answered '.$response->status());
            }
        } catch (ConnectionException $e) {
            Log::warning('HIBP lookup failed', ['error' => $e->getMessage()]);

            return (bool) config('supabase-auth.hibp.fail_closed', false);
        }

        foreach (preg_split('/\r?\n/', $response->body()) ?: [] as $line) {
            [$hashSuffix, $count] = array_pad(explode(':', trim($line), 2), 2, '0');

            if (hash_equals($suffix, strtoupper($hashSuffix)) && (int) $count > 0) {
                return true;
            }
        }

        return false;
    }
}
