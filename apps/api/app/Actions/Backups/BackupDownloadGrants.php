<?php

declare(strict_types=1);

namespace App\Actions\Backups;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;

/**
 * The right to download ONE backup archive ONCE, given to the
 * administrator who asked for the link. The signed link carries a random
 * grant; the cache remembers, for the lifetime of the link, which archive
 * and which administrator it was issued for, and forgets it at the first
 * download: a link found later in a proxy log or a browser history serves
 * nothing.
 */
final class BackupDownloadGrants
{
    private const PREFIX = 'backup-download:';

    public function __construct(private readonly Cache $cache) {}

    /**
     * @return string the grant to put in the signed link
     */
    public function issue(string $archive, int|string $userId, int $seconds): string
    {
        $grant = Str::random(48);

        $this->cache->put($this->key($grant), ['archive' => $archive, 'user_id' => $userId], $seconds);

        return $grant;
    }

    /**
     * Consumes the grant: the id of the administrator it was issued to, or
     * null when it is unknown, expired, already used or for another archive.
     */
    public function redeem(string $grant, string $archive): int|string|null
    {
        if ($grant === '') {
            return null;
        }

        $key = $this->key($grant);
        $issued = $this->cache->get($key);

        if (! is_array($issued) || ($issued['archive'] ?? null) !== $archive) {
            return null;
        }

        // `add` is atomic: of two simultaneous requests, one only passes.
        if (! $this->cache->add($key.':used', true, 3600)) {
            return null;
        }

        $this->cache->forget($key);

        $userId = $issued['user_id'] ?? null;

        return is_int($userId) || is_string($userId) ? $userId : null;
    }

    private function key(string $grant): string
    {
        return self::PREFIX.hash('sha256', $grant);
    }
}
