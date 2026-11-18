<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Push;

use Illuminate\Database\Connection;
use SupabaseLaravel\Rls\RlsManager;

/**
 * The ledger of handled mutations (`sync_mutations`): the idempotency of the
 * push. A row is written in the transaction of the change it records (so a
 * rolled-back change leaves no trace and the same id can be sent again), and
 * read as the service role (the table is not granted to the caller's role).
 *
 * An entry belongs to the caller that sent it. A caller who sends an id that
 * belongs to somebody else learns nothing about it (see PushService).
 */
class MutationLedger
{
    public function __construct(private readonly RlsManager $rls) {}

    private function db(): Connection
    {
        /** @var Connection $connection */
        $connection = $this->rls->connection();

        return $connection;
    }

    /**
     * @return array{user: string, table: string, key: string, kind: string, outcome: array<string, mixed>}|null
     */
    public function find(string $id): ?array
    {
        /** @var object{user_id: string, table_name: string, row_key: string, kind: string, outcome: string}|null $row */
        $row = $this->rls->asService(fn (): ?object => $this->db()->selectOne(
            'select user_id, table_name, row_key, kind, outcome::text as outcome from public.sync_mutations where id = ?',
            [$id],
        ));

        if ($row === null) {
            return null;
        }

        $outcome = json_decode($row->outcome, true);

        return ['user' => $row->user_id, 'table' => $row->table_name, 'key' => $row->row_key, 'kind' => $row->kind, 'outcome' => is_array($outcome) ? $outcome : []];
    }

    /**
     * Records the outcome of a mutation. Never overwrites: when the id is
     * already there (another request recorded it first) nothing changes and
     * false comes back.
     *
     * @param  array<string, mixed>  $outcome
     */
    public function record(string $id, string $user, string $table, string $key, array $outcome, string $kind = 'update'): bool
    {
        return (bool) $this->rls->asService(fn (): int => $this->db()->affectingStatement(
            'insert into public.sync_mutations (id, user_id, table_name, row_key, kind, outcome)
             values (?, ?, ?, ?, ?, ?::jsonb) on conflict (id) do nothing',
            [$id, $user, $table, $key, $kind, (string) json_encode($outcome, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
        ));
    }

    /**
     * Entries of a caller still in the ledger.
     */
    public function count(string $user): int
    {
        return (int) $this->rls->asService(fn (): mixed => $this->db()->scalar(
            'select count(*) from public.sync_mutations where user_id = ?',
            [$user],
        ));
    }

    /**
     * Removes the entries older than `$days` days.
     */
    public function prune(int $days): int
    {
        return (int) $this->rls->asService(fn (): int => $this->db()->affectingStatement(
            'delete from public.sync_mutations where created_at < pg_catalog.now() - make_interval(days => ?)',
            [$days],
        ));
    }
}
