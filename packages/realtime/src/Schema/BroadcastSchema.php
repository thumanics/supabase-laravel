<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Schema;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use RuntimeException;
use SupabaseLaravel\Realtime\Support\Sql;
use Throwable;

/**
 * DDL of "Broadcast from the Database": realtime.send() and
 * realtime.broadcast_changes(), the SQL entry points a trigger calls to
 * broadcast a message (same names and arguments as Supabase Realtime).
 *
 * Both write one row in realtime_broadcasts, in the caller's transaction
 * (gone with a rollback), and wake the listener (`realtime:listen`), which
 * relays the message through the application broadcaster and keeps the row
 * for Broadcast Replay until the retention prunes it.
 *
 * Who wins: the Supabase Realtime (Phoenix) server installs functions of
 * the same name and signature in the same schema, which write to its own
 * realtime.messages table. install() REPLACES them: on this platform every
 * broadcast goes through the application (channel rules, replay store).
 * A server that runs its migrations after this one puts its own back:
 * `php artisan realtime:sync` installs these again. The functions created
 * here carry a comment marker, and drop() only removes marked functions.
 */
class BroadcastSchema
{
    public const MARKER = 'supabase-laravel/realtime: broadcast from the database';

    private const SEND = 'realtime.send(jsonb, text, text, boolean)';

    private const CHANGES = 'realtime.broadcast_changes(text, text, text, text, text, record, record, text)';

    public function __construct(
        protected ConnectionResolverInterface $db,
        protected Repository $config,
    ) {}

    /**
     * SECURITY DEFINER with an empty search_path: the caller has no
     * privilege on realtime_broadcasts, the function (owned by the
     * migration role) writes for it and nothing can shadow pg_catalog.
     * The functions are dropped and created again (never `create or
     * replace`, which keeps the grants of the function it replaces);
     * EXECUTE is revoked from PUBLIC, from anon and from authenticated,
     * and granted to the roles of `realtime.broadcast.execute_roles` only
     * (default: service_role).
     *
     * @return bool false when an existing function could not be replaced (not its owner)
     */
    public function install(): bool
    {
        $connection = $this->connection();
        $table = Sql::identifier('public.'.$connection->getTablePrefix().$this->table());
        $channel = Sql::literal(Sql::name((string) $this->config->get('realtime.outbox.channel', 'realtime')));
        $marker = Sql::literal(self::MARKER);

        // In a savepoint: a refusal (the functions belong to another role)
        // is rolled back there and never aborts the transaction of the
        // caller, e.g. the migration that just created the table.
        $connection->beginTransaction();

        try {
            $connection->getPdo()->exec(<<<SQL
                create schema if not exists realtime;

                -- Dropped, not replaced: `create or replace` keeps the grants of
                -- the previous function, whoever made them.
                drop function if exists realtime.broadcast_changes(text, text, text, text, text, record, record, text);
                drop function if exists realtime.send(jsonb, text, text, boolean);

                create function realtime.send(payload jsonb, event text, topic text, private boolean default true)
                returns void
                language plpgsql
                security definer
                set search_path = ''
                as \$function\$
                declare
                    v_channel text := topic;
                    v_private boolean := coalesce(private, true);
                begin
                    if topic is null or topic !~ '^[A-Za-z0-9_.:-]{1,200}\$' then
                        raise exception 'realtime.send: invalid topic' using errcode = '22023';
                    end if;

                    if event is null or event !~ '^[A-Za-z0-9_.:-]{1,100}\$' or event ~ '^(pusher:|pusher_internal:|client-|phx_|presence_)' then
                        raise exception 'realtime.send: invalid event' using errcode = '22023';
                    end if;

                    if payload is null or pg_catalog.jsonb_typeof(payload) <> 'object' then
                        raise exception 'realtime.send: the payload must be a JSON object' using errcode = '22023';
                    end if;

                    if pg_catalog.octet_length(payload::text) > 262144 then
                        raise exception 'realtime.send: the payload must not exceed 256 KB' using errcode = '22023';
                    end if;

                    -- One name for a channel, as the broadcaster knows it: a
                    -- private topic is `private-<topic>`; a name that already
                    -- carries a guarded prefix is private whatever the flag.
                    if topic ~ '^(private|presence)-' then
                        v_private := true;
                    elsif v_private then
                        v_channel := 'private-' || topic;
                    end if;

                    insert into {$table} (topic, event, payload, private, created_at)
                    values (v_channel, event, payload, v_private, pg_catalog.clock_timestamp());

                    -- Delivered at commit only; the listener drains what is pending.
                    perform pg_catalog.pg_notify({$channel}, 'broadcast');
                end
                \$function\$;

                create function realtime.broadcast_changes(
                    topic_name text,
                    event_name text,
                    operation text,
                    table_name text,
                    table_schema text,
                    new record,
                    old record,
                    level text default 'ROW'
                )
                returns void
                language plpgsql
                security definer
                set search_path = ''
                as \$function\$
                begin
                    perform realtime.send(
                        pg_catalog.jsonb_build_object(
                            'schema', table_schema,
                            'table', table_name,
                            'operation', operation,
                            'record', pg_catalog.to_jsonb(new),
                            'old_record', pg_catalog.to_jsonb(old)
                        ),
                        event_name,
                        topic_name,
                        true
                    );
                end
                \$function\$;

                comment on function realtime.send(jsonb, text, text, boolean) is {$marker};
                comment on function realtime.broadcast_changes(text, text, text, text, text, record, record, text) is {$marker};

                revoke all on function realtime.send(jsonb, text, text, boolean) from public;
                revoke all on function realtime.broadcast_changes(text, text, text, text, text, record, record, text) from public;
                SQL);

            $granted = $this->executeRoles();

            // Never left to a default: the user roles lose EXECUTE by name too,
            // unless the configuration lists them.
            foreach (array_diff(['anon', 'authenticated'], $granted) as $role) {
                $connection->getPdo()->exec(sprintf(
                    'do $$ begin if exists (select 1 from pg_catalog.pg_roles where rolname = %s) then revoke all on function %s from %s; revoke all on function %s from %s; end if; end $$',
                    Sql::literal($role),
                    self::SEND,
                    Sql::identifier($role),
                    self::CHANGES,
                    Sql::identifier($role),
                ));
            }

            foreach ($granted as $role) {
                $connection->getPdo()->exec(sprintf(
                    'do $$ begin if exists (select 1 from pg_catalog.pg_roles where rolname = %s) then grant usage on schema realtime to %s; grant execute on function %s to %s; grant execute on function %s to %s; end if; end $$',
                    Sql::literal($role),
                    Sql::identifier($role),
                    self::SEND,
                    Sql::identifier($role),
                    self::CHANGES,
                    Sql::identifier($role),
                ));
            }

            $connection->commit();
        } catch (Throwable $exception) {
            $connection->rollBack();

            if (! str_contains($exception->getMessage(), '42501')) {
                throw $exception;
            }

            return false;
        }

        return true;
    }

    /**
     * Drops the functions this package created (comment marker), never
     * those of another owner of the schema.
     */
    public function drop(): void
    {
        $connection = $this->connection();

        foreach ([self::CHANGES, self::SEND] as $signature) {
            $row = $connection->selectOne(
                'select pg_catalog.obj_description(pg_catalog.to_regprocedure(?), ?) as marker',
                [$signature, 'pg_proc'],
            );

            if ($row !== null && $row->marker === self::MARKER) {
                $connection->unprepared("drop function if exists {$signature}");
            }
        }
    }

    public function table(): string
    {
        return Sql::name((string) $this->config->get('realtime.broadcast.table', 'realtime_broadcasts'));
    }

    public function connection(): Connection
    {
        $name = $this->config->get('realtime.connection');
        $connection = $this->db->connection(is_string($name) && $name !== '' ? $name : null);

        if (! $connection instanceof Connection) {
            throw new RuntimeException('realtime: broadcasts need a PDO connection.');
        }

        return $connection;
    }

    /**
     * @return list<string>
     */
    protected function executeRoles(): array
    {
        $roles = [];

        foreach ((array) $this->config->get('realtime.broadcast.execute_roles', ['service_role']) as $role) {
            if (is_string($role) && preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) === 1 && ! in_array($role, ['public', 'anon'], true)) {
                $roles[] = $role;
            }
        }

        return $roles;
    }
}
