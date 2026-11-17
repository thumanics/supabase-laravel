<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Support;

use Illuminate\Http\Request;

/**
 * The opaque position of a client in the change journal.
 *
 * Two kinds, one token the client sends back untouched:
 *
 *  - `change`: everything up to `(xid, seq)` was delivered; the next pull
 *    returns the journal entries after it, in `(xid, seq)` order;
 *  - `snapshot`: the first read of a table is being paged by primary key
 *    (`table`, after `key`); `(xid, seq)` is the position the replay of the
 *    journal starts from once the snapshot is complete (the boundary taken
 *    before the first page was read).
 *
 * The token carries the epoch it was issued in and a hash of the table list
 * it is valid for: a cursor says "I have seen everything of THESE tables up
 * to here", which is meaningless for another list.
 */
final class Cursor
{
    private const MAX_POSITION = 1 << 62;

    private function __construct(
        public readonly string $epoch,
        public readonly string $tables,
        public readonly int $xid,
        public readonly int $seq,
        public readonly ?string $table = null,
        public readonly ?string $key = null,
    ) {}

    public static function change(string $epoch, string $tablesHash, int $xid, int $seq): self
    {
        return new self($epoch, $tablesHash, $xid, $seq);
    }

    public static function snapshot(string $epoch, string $tablesHash, int $xid, int $seq, string $table, ?string $key): self
    {
        return new self($epoch, $tablesHash, $xid, $seq, $table, $key);
    }

    /**
     * @param  list<string>  $tables  sorted
     */
    public static function hashOf(array $tables): string
    {
        return substr(hash('sha256', implode(',', $tables)), 0, 12);
    }

    public function isSnapshot(): bool
    {
        return $this->table !== null;
    }

    /**
     * The token the client keeps: the payload and its HMAC-SHA256, computed
     * with the application key over the payload AND the caller it was issued
     * to (the caller is not in the token). A client cannot aim a position of
     * its own at the journal, nor use another caller's cursor.
     */
    public function encode(string $caller): string
    {
        $payload = ['v' => 1, 'e' => $this->epoch, 't' => $this->tables, 'x' => $this->xid, 's' => $this->seq];
        if ($this->table !== null) {
            $payload['n'] = $this->table;
            $payload['k'] = $this->key;
        }
        $json = (string) json_encode($payload);

        return self::base64($json).'.'.self::base64(self::mac($json, $caller));
    }

    /**
     * Null for anything this server did not issue to this caller: no
     * signature, a wrong one, a payload of another shape. The caller starts
     * again (`resync`), it never gets data for a cursor it forged.
     */
    public static function decode(string $token, string $caller): ?self
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }

        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $signature = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if (! is_string($json) || ! is_string($signature) || ! hash_equals(self::mac($json, $caller), $signature)) {
            return null;
        }

        $payload = json_decode($json, true);

        if (! is_array($payload)
            || ($payload['v'] ?? null) !== 1
            || ! is_string($payload['e'] ?? null)
            || ! is_string($payload['t'] ?? null)
            || ! is_int($payload['x'] ?? null)
            || ! is_int($payload['s'] ?? null)
            || (($payload['n'] ?? null) !== null && ! is_string($payload['n']))
            || (($payload['k'] ?? null) !== null && ! is_string($payload['k']))
            || $payload['x'] < 0 || $payload['x'] > self::MAX_POSITION
            || $payload['s'] < 0 || $payload['s'] > self::MAX_POSITION) {
            return null;
        }

        return new self(
            $payload['e'],
            $payload['t'],
            $payload['x'],
            $payload['s'],
            isset($payload['n']) ? $payload['n'] : null,
            isset($payload['k']) ? $payload['k'] : null,
        );
    }

    /**
     * Who a cursor is issued to: the account, else the token or API key the
     * Data API authenticated the call with.
     */
    public static function callerOf(Request $request): string
    {
        $user = $request->user();
        if ($user !== null) {
            return 'user:'.$user->getAuthIdentifier();
        }

        $token = $request->bearerToken() ?? $request->headers->get('apikey');

        return is_string($token) && $token !== '' ? 'token:'.hash('sha256', $token) : 'ip:'.$request->ip();
    }

    private static function mac(string $json, string $caller): string
    {
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }

        return hash_hmac('sha256', $json.'
'.$caller, $key, true);
    }

    private static function base64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * True when this position is strictly before `(xid, seq)`.
     */
    public function isBefore(int $xid, int $seq): bool
    {
        return $this->xid < $xid || ($this->xid === $xid && $this->seq < $seq);
    }
}
