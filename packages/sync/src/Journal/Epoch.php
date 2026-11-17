<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Journal;

use Illuminate\Database\Connection;
use SupabaseLaravel\Rls\RlsManager;

/**
 * The epoch: a value that changes whenever the database goes back in time
 * (a restore to a point in time, a dump restored over it), because the
 * transaction ids and the cursors that were handed out then mean nothing
 * any more. A client that sees another epoch drops its copy and starts again.
 *
 * It is derived, not just stored, because a restore rewinds `sync_meta` with
 * everything else. It combines:
 *
 *  - the stored value of `sync_meta` (rotated by `sync:epoch --rotate`, which
 *    `backup:restore --force` runs);
 *  - the oid of the current database (a dump restored into a database that
 *    was dropped and created again, or another database, differs);
 *  - the ids of the restores the database companion carried out
 *    (`database_restore_requests` rows with status `completed`): the
 *    companion (production/postgres-ha/scripts/backup-loop.sh) writes the
 *    row of a restore AFTER the restore, so it survives the rewind, and every
 *    restore adds an id that was never there: the epoch cannot return to a
 *    value it had before.
 *
 * Read it inside `RlsManager::asService()`.
 */
class Epoch
{
    public function __construct(private readonly RlsManager $rls) {}

    private function db(): Connection
    {
        /** @var Connection $connection */
        $connection = $this->rls->connection();

        return $connection;
    }

    public function current(): string
    {
        $db = $this->db();

        $stored = (string) $db->scalar("select value from public.sync_meta where key = 'epoch'");
        $database = (string) $db->scalar('select oid::text from pg_catalog.pg_database where datname = pg_catalog.current_database()');

        $restores = '';
        if ($db->scalar("select to_regclass('public.database_restore_requests') is not null") === true) {
            $restores = (string) $db->scalar("select coalesce(string_agg(id::text, ',' order by id), '') from public.database_restore_requests where status = 'completed'");
        }

        return substr(hash('sha256', $stored.'|'.$database.'|'.$restores), 0, 16);
    }

    /**
     * Gives the database a new stored value: every client starts again.
     */
    public function rotate(): void
    {
        $this->db()->statement(
            "insert into public.sync_meta (key, value) values ('epoch', gen_random_uuid()::text)
             on conflict (key) do update set value = excluded.value, updated_at = pg_catalog.now()",
        );
    }
}
