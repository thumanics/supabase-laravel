<?php

declare(strict_types=1);

namespace App\Services\Studio;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The three tables the API shares with the backup companion of the database
 * stack (see the migration create_database_backup_tables): the remote
 * repository an administrator sets, what the companion last reported, and
 * the restores asked from the Studio.
 *
 * The API only reads and writes rows: pgBackRest runs in the companion. The
 * secret of the remote repository is encrypted by PostgreSQL
 * (pgp_sym_encrypt) and is never selected here.
 */
class DatabaseBackups
{
    public const RESTORE_OPEN_STATUSES = ['pending', 'accepted'];

    private const REMOTE_DEFAULTS = [
        'enabled' => false,
        's3_endpoint' => null,
        's3_region' => null,
        's3_bucket' => null,
        's3_path' => '/pgbackrest',
        's3_uri_style' => 'host',
        's3_key_id' => null,
        'verify_tls' => true,
        'retention_full' => 2,
    ];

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
            'remote_state' => null,
            'remote_error' => null,
            'remote_checked_at' => null,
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
        $items = $this->items($stanza);

        return [
            'available' => true,
            'reason' => null,
            'checked_at' => $this->iso($row->checked_at),
            'items' => $items,
            'repositories' => $this->repositories($stanza),
            'restorable_from' => $this->oldestFull($items)?->format('Y-m-d\TH:i:s\Z'),
            'remote_state' => $row->remote_state,
            'remote_error' => $row->remote_error,
            'remote_checked_at' => $this->iso($row->remote_checked_at),
        ];
    }

    /**
     * The oldest instant a restore can reach: the end of the oldest full
     * backup the companion reported. Null without a report or a full backup.
     */
    public function oldestRestorable(): ?CarbonImmutable
    {
        $row = $this->statusRow();

        return $row === null ? null : $this->oldestFull($this->items($this->stanza($row->info)));
    }

    /**
     * The remote repository, without its secret.
     *
     * @return array<string, mixed>
     */
    public function remote(): array
    {
        $state = ['key_configured' => $this->keyConfigured()];

        try {
            $row = $this->transaction(static fn (): ?object => DB::table('backup_remote_settings')
                ->where('id', 1)
                ->selectRaw('enabled, s3_endpoint, s3_region, s3_bucket, s3_path, s3_uri_style, s3_key_id, verify_tls, retention_full, updated_at, (s3_secret is not null) as has_secret')
                ->first());
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->reason($e)] + self::REMOTE_DEFAULTS + ['has_secret' => false, 'updated_at' => null] + $state;
        }

        if ($row === null) {
            return ['available' => true, 'reason' => null] + self::REMOTE_DEFAULTS + ['has_secret' => false, 'updated_at' => null] + $state;
        }

        return [
            'available' => true,
            'reason' => null,
            'enabled' => (bool) $row->enabled,
            's3_endpoint' => $row->s3_endpoint,
            's3_region' => $row->s3_region,
            's3_bucket' => $row->s3_bucket,
            's3_path' => (string) $row->s3_path,
            's3_uri_style' => (string) $row->s3_uri_style,
            's3_key_id' => $row->s3_key_id,
            'verify_tls' => (bool) $row->verify_tls,
            'retention_full' => (int) $row->retention_full,
            'has_secret' => (bool) $row->has_secret,
            'updated_at' => $this->iso($row->updated_at),
        ] + $state;
    }

    public function hasStoredSecret(): bool
    {
        return DB::table('backup_remote_settings')->where('id', 1)->whereNotNull('s3_secret')->exists();
    }

    /**
     * Writes the single row. Values left out keep what is stored (or the
     * default of the column); a null secret keeps the stored one.
     *
     * @param  array<string, mixed>  $values  columns of backup_remote_settings, without the secret
     */
    public function saveRemote(array $values, ?string $secret, int|string|null $userId): void
    {
        $key = $this->key();

        DB::transaction(function () use ($values, $secret, $userId, $key): void {
            $values = array_intersect_key($values, self::REMOTE_DEFAULTS) + ['updated_by' => $userId, 'updated_at' => DB::raw('now()')];

            DB::table('backup_remote_settings')->updateOrInsert(['id' => 1], $values);

            if ($secret === null) {
                return;
            }

            try {
                DB::update('update backup_remote_settings set s3_secret = pgp_sym_encrypt(?, ?) where id = 1', [$secret, $key]);
            } catch (Throwable) {
                // The message of the driver quotes the bindings: the secret
                // and the key must reach neither the log nor the answer.
                throw new RuntimeException('The secret of the remote repository could not be encrypted (pgcrypto).');
            }
        });
    }

    /** Switches the remote repository off and forgets its credentials. */
    public function removeRemote(int|string|null $userId): void
    {
        DB::table('backup_remote_settings')->where('id', 1)->update([
            'enabled' => false,
            's3_key_id' => null,
            's3_secret' => null,
            'updated_by' => $userId,
            'updated_at' => DB::raw('now()'),
        ]);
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
     * @return list<array{label: string, type: string, started_at: string|null, stopped_at: string|null, size: int|null, repository: string}>
     */
    private function items(array $stanza): array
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
                'repository' => (int) ($backup['database']['repo-key'] ?? 1) === 2 ? 'remote' : 'local',
            ];
        }

        usort($items, static fn (array $a, array $b): int => strcmp((string) $b['stopped_at'], (string) $a['stopped_at']));

        return $items;
    }

    /**
     * @param  array<string, mixed>  $stanza
     * @return list<array{key: int, name: string, ok: bool, message: string|null}>
     */
    private function repositories(array $stanza): array
    {
        $repositories = [];

        foreach ((array) ($stanza['repo'] ?? []) as $repo) {
            if (! is_array($repo)) {
                continue;
            }

            $key = (int) ($repo['key'] ?? 0);
            $message = $repo['status']['message'] ?? null;

            $repositories[] = [
                'key' => $key,
                'name' => $key === 2 ? 'remote' : 'local',
                'ok' => (int) ($repo['status']['code'] ?? -1) === 0,
                'message' => is_string($message) && $message !== '' ? $message : null,
            ];
        }

        return $repositories;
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
