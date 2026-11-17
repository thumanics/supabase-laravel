<?php

declare(strict_types=1);

namespace App\Services\Studio;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The three tables the API shares with the backup companion of the database
 * stack (see the migrations create_database_backup_tables and
 * create_backup_remotes_table): the remote storages an administrator sets
 * (each one more pgBackRest repository, numbered 2 to 9), what the
 * companion last reported, and the restores asked from the Studio.
 *
 * The API only reads and writes rows: pgBackRest runs in the companion,
 * which also writes the state of each storage back. The secret of a
 * storage is encrypted by PostgreSQL (pgp_sym_encrypt) and is never
 * selected here.
 */
class DatabaseBackups
{
    public const RESTORE_OPEN_STATUSES = ['pending', 'accepted'];

    /** pgBackRest repository numbers of the remote storages (1 is the local one). */
    public const REMOTE_KEYS = [2, 3, 4, 5, 6, 7, 8, 9];

    public const REMOTE_STATES = ['pending', 'ok', 'error', 'disabled'];

    /** Columns of backup_remotes an administrator sets, without the secret. */
    private const REMOTE_COLUMNS = [
        'name', 'enabled', 's3_endpoint', 's3_region', 's3_bucket', 's3_path',
        's3_uri_style', 's3_key_id', 'verify_tls', 'retention_full',
    ];

    /** Those the companion has to apply again when they change. */
    private const REMOTE_APPLIED = [
        'enabled', 's3_endpoint', 's3_region', 's3_bucket', 's3_path', 's3_uri_style', 's3_key_id', 'verify_tls',
    ];

    private const REMOTE_SELECT = 'id, name, repo_key, enabled, s3_endpoint, s3_region, s3_bucket, s3_path, s3_uri_style, s3_key_id, verify_tls, retention_full, state, error, checked_at, created_at, updated_at';

    /** The key the secret is encrypted with, shared with the database stack. */
    public function key(): string
    {
        return trim((string) config('studio.database.backup_settings_key'));
    }

    public function keyConfigured(): bool
    {
        return $this->key() !== '';
    }

    public function restoreEnabled(): bool
    {
        return (bool) config('studio.database.restore_enabled');
    }

    /**
     * What the companion last reported, normalised.
     *
     * @return array<string, mixed>
     */
    public function backups(): array
    {
        $empty = [
            'checked_at' => null,
            'items' => [],
            'repositories' => [],
            'restorable_from' => null,
        ];

        try {
            $row = $this->statusRow();
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->reason($e)] + $empty;
        }

        if ($row === null) {
            return ['available' => false, 'reason' => 'no_report'] + $empty;
        }

        $stanza = $this->stanza($row->info);
        $names = $this->remoteNames();
        $items = $this->items($stanza, $names);

        return [
            'available' => true,
            'reason' => null,
            'checked_at' => $this->iso($row->checked_at),
            'items' => $items,
            'repositories' => $this->repositories($stanza, $names),
            'restorable_from' => $this->oldestFull($items)?->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * The oldest instant a restore can reach: the end of the oldest full
     * backup the companion reported. Null without a report or a full backup.
     */
    public function oldestRestorable(): ?CarbonImmutable
    {
        $row = $this->statusRow();

        return $row === null ? null : $this->oldestFull($this->items($this->stanza($row->info), []));
    }

    /**
     * The remote storages, without their secrets, in the order of their
     * repository numbers.
     *
     * @return array{available: bool, reason: string|null, key_configured: bool, max: int, items: list<array<string, mixed>>}
     */
    public function remotes(): array
    {
        $state = ['key_configured' => $this->keyConfigured(), 'max' => count(self::REMOTE_KEYS)];

        try {
            $rows = $this->remoteRows();
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->reason($e)] + $state + ['items' => []];
        }

        return ['available' => true, 'reason' => null] + $state + [
            'items' => array_map(fn (object $row): array => $this->remoteItem($row), $rows),
        ];
    }

    /**
     * How many storages there are, and in which state the companion left
     * them: what the overview shows.
     *
     * @return array<string, mixed>
     */
    public function remotesSummary(): array
    {
        $counts = ['total' => 0, 'ok' => 0, 'error' => 0, 'pending' => 0, 'disabled' => 0];
        $state = ['key_configured' => $this->keyConfigured()];

        try {
            $rows = $this->remoteRows();
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->reason($e)] + $counts + $state;
        }

        foreach ($rows as $row) {
            $counts['total']++;
            $counts[$this->remoteState($row->state)]++;
        }

        return ['available' => true, 'reason' => null] + $counts + $state;
    }

    /**
     * One storage, without its secret; null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function findRemote(int $id): ?array
    {
        $row = DB::table('backup_remotes')->where('id', $id)->selectRaw(self::REMOTE_SELECT)->first();

        return $row === null ? null : $this->remoteItem($row);
    }

    /** Whether another storage already points to this endpoint, bucket and path. */
    public function remoteTargetTaken(string $endpoint, string $bucket, string $path, ?int $exceptId = null): bool
    {
        return DB::table('backup_remotes')
            ->whereRaw('lower(s3_endpoint) = ?', [strtolower($endpoint)])
            ->where('s3_bucket', $bucket)
            ->where('s3_path', $path)
            ->when($exceptId !== null, static fn ($query) => $query->where('id', '!=', $exceptId))
            ->exists();
    }

    /**
     * Adds a storage on the lowest free repository number; null when the
     * eight of them are taken. Values left out take the default of their
     * column.
     *
     * @param  array<string, mixed>  $values  columns of backup_remotes, without the secret
     * @return array<string, mixed>|null
     */
    public function createRemote(array $values, string $secret, int|string|null $userId): ?array
    {
        return DB::transaction(function () use ($values, $secret, $userId): ?array {
            DB::select("select pg_advisory_xact_lock(hashtext('backup_remotes'))");

            $used = DB::table('backup_remotes')->pluck('repo_key')->map(static fn ($key): int => (int) $key)->all();
            $free = array_values(array_diff(self::REMOTE_KEYS, $used));

            if ($free === []) {
                return null;
            }

            $id = (int) DB::table('backup_remotes')->insertGetId(array_intersect_key($values, array_flip(self::REMOTE_COLUMNS)) + [
                'repo_key' => $free[0],
                // Replaced by the ciphertext before the transaction ends.
                's3_secret' => DB::raw("''::bytea"),
                'state' => 'pending',
                'updated_by' => $userId,
            ]);

            $this->encryptRemoteSecret($id, $secret);

            return $this->findRemote($id);
        });
    }

    /**
     * Changes a storage; null when there is none. Values left out keep
     * what is stored, a null secret keeps the stored one. The state goes
     * back to `pending` when the companion has something to apply again.
     *
     * @param  array<string, mixed>  $values  columns of backup_remotes, without the secret
     * @return array<string, mixed>|null
     */
    public function updateRemote(int $id, array $values, ?string $secret, int|string|null $userId): ?array
    {
        return DB::transaction(function () use ($id, $values, $secret, $userId): ?array {
            $row = DB::table('backup_remotes')->where('id', $id)->selectRaw(self::REMOTE_SELECT)->lockForUpdate()->first();

            if ($row === null) {
                return null;
            }

            $values = array_intersect_key($values, array_flip(self::REMOTE_COLUMNS));
            $stored = $this->remoteItem($row);
            $applied = $secret !== null;

            foreach (self::REMOTE_APPLIED as $column) {
                $applied = $applied || (array_key_exists($column, $values) && $values[$column] !== $stored[$column]);
            }

            DB::table('backup_remotes')->where('id', $id)->update($values
                + ($applied ? ['state' => 'pending', 'error' => null] : [])
                + ['updated_by' => $userId, 'updated_at' => DB::raw('now()')]);

            if ($secret !== null) {
                $this->encryptRemoteSecret($id, $secret);
            }

            return $this->findRemote($id);
        });
    }

    /**
     * Removes a storage, its credentials with it: its repository number is
     * free again. The row as it was, or null when there was none.
     *
     * @return array<string, mixed>|null
     */
    public function deleteRemote(int $id): ?array
    {
        return DB::transaction(function () use ($id): ?array {
            $stored = $this->findRemote($id);

            if ($stored !== null) {
                DB::table('backup_remotes')->where('id', $id)->delete();
            }

            return $stored;
        });
    }

    private function encryptRemoteSecret(int $id, string $secret): void
    {
        try {
            DB::update('update backup_remotes set s3_secret = pgp_sym_encrypt(?, ?) where id = ?', [$secret, $this->key(), $id]);
        } catch (Throwable) {
            // The message of the driver quotes the bindings: the secret
            // and the key must reach neither the log nor the answer.
            throw new RuntimeException('The secret of the remote storage could not be encrypted (pgcrypto).');
        }
    }

    /**
     * @return list<object>
     */
    private function remoteRows(): array
    {
        return $this->transaction(static fn (): array => array_values(DB::table('backup_remotes')
            ->selectRaw(self::REMOTE_SELECT)
            ->orderBy('repo_key')
            ->get()
            ->all()));
    }

    /**
     * Names of the storages by repository number; empty when they cannot
     * be read.
     *
     * @return array<int, string>
     */
    private function remoteNames(): array
    {
        try {
            $rows = $this->remoteRows();
        } catch (Throwable) {
            return [];
        }

        $names = [];

        foreach ($rows as $row) {
            $names[(int) $row->repo_key] = (string) $row->name;
        }

        return $names;
    }

    /**
     * @return array<string, mixed>
     */
    private function remoteItem(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'name' => (string) $row->name,
            'repo_key' => (int) $row->repo_key,
            'enabled' => (bool) $row->enabled,
            's3_endpoint' => (string) $row->s3_endpoint,
            's3_region' => (string) $row->s3_region,
            's3_bucket' => (string) $row->s3_bucket,
            's3_path' => (string) $row->s3_path,
            's3_uri_style' => (string) $row->s3_uri_style,
            's3_key_id' => (string) $row->s3_key_id,
            'verify_tls' => (bool) $row->verify_tls,
            'retention_full' => (int) $row->retention_full,
            'state' => $this->remoteState($row->state),
            'error' => $row->error,
            'checked_at' => $this->iso($row->checked_at),
            'created_at' => $this->iso($row->created_at),
            'updated_at' => $this->iso($row->updated_at),
        ];
    }

    /** What the companion wrote, held to the four states the Studio knows. */
    private function remoteState(mixed $state): string
    {
        return in_array($state, self::REMOTE_STATES, true) ? $state : 'pending';
    }

    /**
     * The latest restores asked from the Studio.
     *
     * @return array{enabled: bool, available: bool, reason: string|null, items: list<array<string, mixed>>}
     */
    public function restoreRequests(int $limit = 5): array
    {
        $state = ['enabled' => $this->restoreEnabled()];

        try {
            $rows = $this->transaction(static fn (): array => DB::table('database_restore_requests')
                ->orderByDesc('requested_at')
                ->limit($limit)
                ->get()
                ->all());
        } catch (Throwable $e) {
            return $state + ['available' => false, 'reason' => $this->reason($e), 'items' => []];
        }

        return $state + [
            'available' => true,
            'reason' => null,
            'items' => array_map(fn (object $row): array => $this->restoreRequest($row), array_values($rows)),
        ];
    }

    /**
     * Files a restore to `$target`, unless one is still pending or being
     * carried out (null then). One at a time, also between two requests
     * sent together.
     *
     * @return array<string, mixed>|null
     */
    public function requestRestore(string $id, CarbonImmutable $target, int|string|null $userId): ?array
    {
        return DB::transaction(function () use ($id, $target, $userId): ?array {
            DB::select("select pg_advisory_xact_lock(hashtext('database_restore_requests'))");

            if (DB::table('database_restore_requests')->whereIn('status', self::RESTORE_OPEN_STATUSES)->exists()) {
                return null;
            }

            DB::table('database_restore_requests')->insert([
                'id' => $id,
                'target' => $target->utc()->format('Y-m-d H:i:sP'),
                'requested_by' => $userId,
                'status' => 'pending',
            ]);

            return $this->restoreRequest(DB::table('database_restore_requests')->where('id', $id)->sole());
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function restoreRequest(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'target' => $this->iso($row->target),
            'status' => (string) $row->status,
            'message' => $row->message,
            'requested_by' => $row->requested_by === null ? null : (int) $row->requested_by,
            'requested_at' => $this->iso($row->requested_at),
            'finished_at' => $this->iso($row->finished_at),
        ];
    }

    private function statusRow(): ?object
    {
        return $this->transaction(static fn (): ?object => DB::table('backup_status')->where('id', 1)->first());
    }

    /**
     * A read in its own (nested) transaction: a table that is missing must
     * not leave the surrounding transaction unusable.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    private function transaction(callable $read): mixed
    {
        return DB::transaction($read);
    }

    /**
     * The stanza of `pgbackrest info --output=json` (an array of one).
     *
     * @return array<string, mixed>
     */
    private function stanza(mixed $info): array
    {
        $decoded = is_string($info) ? json_decode($info, true) : $info;

        if (! is_array($decoded)) {
            return [];
        }

        $stanza = array_is_list($decoded) ? ($decoded[0] ?? []) : $decoded;

        return is_array($stanza) ? $stanza : [];
    }

    /**
     * @param  array<string, mixed>  $stanza
     * @param  array<int, string>  $names  names of the remote storages by repository number
     * @return list<array{label: string, type: string, started_at: string|null, stopped_at: string|null, size: int|null, repository: array{key: int, name: string|null, remote: bool}}>
     */
    private function items(array $stanza, array $names): array
    {
        $items = [];

        foreach ((array) ($stanza['backup'] ?? []) as $backup) {
            if (! is_array($backup)) {
                continue;
            }

            $size = $backup['info']['size'] ?? null;

            $items[] = [
                'label' => (string) ($backup['label'] ?? ''),
                'type' => (string) ($backup['type'] ?? ''),
                'started_at' => $this->epoch($backup['timestamp']['start'] ?? null),
                'stopped_at' => $this->epoch($backup['timestamp']['stop'] ?? null),
                'size' => is_numeric($size) ? (int) $size : null,
                'repository' => $this->repository((int) ($backup['database']['repo-key'] ?? 1), $names),
            ];
        }

        usort($items, static fn (array $a, array $b): int => strcmp((string) $b['stopped_at'], (string) $a['stopped_at']));

        return $items;
    }

    /**
     * @param  array<string, mixed>  $stanza
     * @param  array<int, string>  $names  names of the remote storages by repository number
     * @return list<array{key: int, name: string|null, remote: bool, ok: bool, message: string|null}>
     */
    private function repositories(array $stanza, array $names): array
    {
        $repositories = [];

        foreach ((array) ($stanza['repo'] ?? []) as $repo) {
            if (! is_array($repo)) {
                continue;
            }

            $key = (int) ($repo['key'] ?? 0);
            $message = $repo['status']['message'] ?? null;

            $repositories[] = $this->repository($key, $names) + [
                'ok' => (int) ($repo['status']['code'] ?? -1) === 0,
                'message' => is_string($message) && $message !== '' ? $message : null,
            ];
        }

        return $repositories;
    }

    /**
     * Repository 1 is the local one (`local`); any other is a remote
     * storage, under its name (null once that storage was removed).
     *
     * @param  array<int, string>  $names
     * @return array{key: int, name: string|null, remote: bool}
     */
    private function repository(int $key, array $names): array
    {
        return $key === 1
            ? ['key' => 1, 'name' => 'local', 'remote' => false]
            : ['key' => $key, 'name' => $names[$key] ?? null, 'remote' => true];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function oldestFull(array $items): ?CarbonImmutable
    {
        $stops = [];

        foreach ($items as $item) {
            if ($item['type'] === 'full' && is_string($item['stopped_at'])) {
                $stops[] = $item['stopped_at'];
            }
        }

        return $stops === [] ? null : CarbonImmutable::parse(min($stops));
    }

    private function epoch(mixed $seconds): ?string
    {
        return is_numeric($seconds) ? CarbonImmutable::createFromTimestampUTC((int) $seconds)->format('Y-m-d\TH:i:s\Z') : null;
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** A short reason, never the message of the driver. */
    private function reason(Throwable $e): string
    {
        return (string) ($e->getPrevious() ?? $e)->getCode() === '42P01' ? 'unsupported' : 'error';
    }
}
