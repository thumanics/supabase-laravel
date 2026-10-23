<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Schema;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use SupabaseLaravel\Realtime\Publications\Publication;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Realtime\Support\Sql;

/**
 * DDL of the outbox: the capture function and the per-table triggers.
 * Every method executes immediately on the configured connection, so call
 * them after the table exists (after Schema::create()).
 *
 * Supabase equivalent: `alter publication supabase_realtime add table x`
 * (https://supabase.com/docs/guides/realtime/postgres-changes#setup).
 */
class PublicationSchema
{
    public const SCHEMA = 'realtime';

    public const FUNCTION = 'realtime.capture_changes';

    public const TRIGGER = 'realtime_outbox';

    public function __construct(
        protected ConnectionResolverInterface $db,
        protected Repository $config,
        protected PublicationRegistry $registry,
    ) {}

    /**
     * (Re)create the schema and the trigger function. SECURITY DEFINER: the
     * writer runs under `authenticated` (rls middleware) and has no privilege
     * on the outbox; the function, owned by the migration role, writes it on
     * their behalf. `search_path = ''` so nothing can shadow pg_catalog.
     *
     * The trigger arguments (TG_ARGV, set by publish() from the publication's
     * `hidden` list) are the columns the outbox must never hold: they are
     * stripped from the new and the old record before the insert, so a
     * password hash or a token never sits in realtime_outbox during the
     * retention, whatever the broadcast later does with the row.
     */
    public function installFunctions(): void
    {
        $outbox = Sql::identifier('public.'.$this->prefix().$this->outboxTable());
        $channel = Sql::literal(Sql::name($this->channel()));
        $schema = Sql::identifier(self::SCHEMA);
        $function = Sql::identifier(self::FUNCTION);

        $this->connection()->getPdo()->exec(<<<SQL
            create schema if not exists {$schema};

            create or replace function {$function}() returns trigger
            language plpgsql
            security definer
            set search_path = ''
            as \$\$
            declare
                v_record jsonb;
                v_old jsonb;
                v_key jsonb;
                v_full_old boolean;
            begin
                -- Primary key of the row (NEW for insert/update, OLD for delete):
                -- what the listener re-reads under each subscriber's claims.
                select coalesce(pg_catalog.jsonb_object_agg(a.attname, (case when TG_OP = 'DELETE' then pg_catalog.to_jsonb(OLD) else pg_catalog.to_jsonb(NEW) end) -> a.attname), '{}'::jsonb)
                into v_key
                from pg_catalog.pg_index i
                join pg_catalog.pg_attribute a on a.attrelid = i.indrelid and a.attnum = any (i.indkey)
                where i.indrelid = TG_RELID and i.indisprimary;

                if TG_OP in ('INSERT', 'UPDATE') then
                    v_record := pg_catalog.to_jsonb(NEW);
                end if;

                if TG_OP in ('UPDATE', 'DELETE') then
                    -- Like Supabase: the old record is limited to the primary
                    -- key unless the table has REPLICA IDENTITY FULL. The
                    -- listener sends the full old row for `table` visibility
                    -- only; in `row` visibility the payload carries the key.
                    select c.relreplident = 'f' into v_full_old
                    from pg_catalog.pg_class c
                    where c.oid = TG_RELID;

                    v_old := case when v_full_old then pg_catalog.to_jsonb(OLD) else v_key end;
                end if;

                -- Hidden columns (trigger arguments) are never stored.
                if TG_NARGS > 0 then
                    v_record := v_record - TG_ARGV;
                    v_old := v_old - TG_ARGV;
                end if;

                -- created_at is the instant the trigger ran, inside the
                -- writer's transaction (clock_timestamp()), not the commit.
                insert into {$outbox} (table_schema, table_name, operation, row_key, record, old_record, created_at)
                values (TG_TABLE_SCHEMA, TG_TABLE_NAME, TG_OP, v_key, v_record, v_old, pg_catalog.clock_timestamp());

                -- Delivered at commit only (never for a rolled back write); the
                -- payload is a hint, the listener drains everything pending.
                perform pg_catalog.pg_notify({$channel}, TG_TABLE_NAME);

                return null;
            end
            \$\$;
            SQL);
    }

    public function dropFunctions(): void
    {
        $this->connection()->statement(sprintf('drop function if exists %s() cascade', Sql::identifier(self::FUNCTION)));
    }

    /**
     * Install the capture trigger on a table, for the given events only
     * (insert/update/delete), with the hidden columns as trigger arguments
     * so the outbox never stores them. Idempotent: an existing trigger is
     * replaced. The package's own tables are refused: a trigger on the
     * outbox would fire on its own insert and recurse until PostgreSQL
     * gives up (54001).
     *
     * @param  list<string>|null  $events  null = the events of the publication in config, or all
     * @param  list<string>|null  $hidden  null = the hidden columns of the publication in config, or none
     */
    public function publish(string $table, ?array $events = null, ?array $hidden = null): void
    {
        $this->assertPublishable($table);

        $publication = $events === null || $hidden === null ? $this->registry->find($table) : null;

        if ($events === null) {
            $events = $publication === null ? Publication::EVENTS : $publication->events;
        }

        if ($hidden === null) {
            $hidden = $publication === null ? [] : $publication->hidden;
        }

        $events = array_values(array_unique(array_map(static fn (string $event): string => strtolower($event), $events)));

        if ($events === [] || array_diff($events, Publication::EVENTS) !== []) {
            throw new InvalidArgumentException("Realtime: events of [{$table}] must be a non-empty subset of insert, update, delete.");
        }

        $arguments = array_map(static fn (string $column): string => Sql::literal(Sql::name($column)), array_values(array_unique($hidden)));

        $this->unpublish($table);

        $this->connection()->statement(sprintf(
            'create trigger %s after %s on %s for each row execute function %s(%s)',
            Sql::identifier(self::TRIGGER),
            implode(' or ', $events),
            $this->table($table),
            Sql::identifier(self::FUNCTION),
            implode(', ', $arguments),
        ));
    }

    /**
     * The outbox and the subscriptions table are the package's own: they
     * can never be published.
     *
     * @throws InvalidArgumentException
     */
    public function assertPublishable(string $table): void
    {
        if (in_array($table, $this->registry->reservedTables(), true)) {
            throw new InvalidArgumentException("Realtime: [{$table}] belongs to the realtime package and cannot be published.");
        }
    }

    public function unpublish(string $table): void
    {
        $this->connection()->statement(sprintf(
            'drop trigger if exists %s on %s',
            Sql::identifier(self::TRIGGER),
            $this->table($table),
        ));
    }

    /**
     * Tables carrying the capture trigger, with the events it fires on.
     *
     * @return array<string, list<string>>
     */
    public function published(): array
    {
        $prefix = $this->prefix();
        $rows = $this->connection()->select(<<<'SQL'
            select c.relname as "table", t.tgtype
            from pg_catalog.pg_trigger t
            join pg_catalog.pg_class c on c.oid = t.tgrelid
            join pg_catalog.pg_namespace n on n.oid = c.relnamespace
            where t.tgname = ? and n.nspname = 'public' and not t.tgisinternal
            order by c.relname
            SQL, [self::TRIGGER]);

        $published = [];

        foreach ($rows as $row) {
            if (! $row instanceof stdClass) {
                continue;
            }

            $table = (string) $row->table;

            if ($prefix !== '' && str_starts_with($table, $prefix)) {
                $table = substr($table, strlen($prefix));
            }

            $published[$table] = $this->eventsFromTriggerType((int) $row->tgtype);
        }

        return $published;
    }

    /**
     * Apply config('realtime.publications') to the tables that exist: install
     * or refresh their triggers, and with $prune drop the triggers of tables
     * no longer declared. Returns the tables now published.
     *
     * @return array{published: list<string>, missing: list<string>, pruned: list<string>}
     */
    public function sync(bool $prune = false): array
    {
        $this->installFunctions();

        $schema = $this->connection()->getSchemaBuilder();
        $published = [];
        $missing = [];
        $pruned = [];

        foreach ($this->registry->all() as $publication) {
            if (! $schema->hasTable($publication->table)) {
                $missing[] = $publication->table;

                continue;
            }

            $this->publish($publication->table, $publication->events, $publication->hidden);
            $published[] = $publication->table;
        }

        if ($prune) {
            foreach (array_keys($this->published()) as $table) {
                if (! $this->registry->has($table)) {
                    $this->unpublish($table);
                    $pruned[] = $table;
                }
            }
        }

        return ['published' => $published, 'missing' => $missing, 'pruned' => $pruned];
    }

    public function connection(): Connection
    {
        $name = $this->config->get('realtime.connection');
        $connection = $this->db->connection(is_string($name) && $name !== '' ? $name : null);

        if (! $connection instanceof Connection) {
            throw new RuntimeException('realtime: publications need a PDO connection.');
        }

        return $connection;
    }

    public function outboxTable(): string
    {
        return (string) $this->config->get('realtime.outbox.table', 'realtime_outbox');
    }

    public function channel(): string
    {
        return (string) $this->config->get('realtime.outbox.channel', 'realtime');
    }

    public function prefix(): string
    {
        return (string) $this->connection()->getTablePrefix();
    }

    protected function table(string $table): string
    {
        return Sql::identifier($this->prefix().$table);
    }

    /**
     * pg_trigger.tgtype bit mask: 4 = insert, 8 = delete, 16 = update.
     *
     * @return list<string>
     */
    protected function eventsFromTriggerType(int $type): array
    {
        $events = [];

        foreach (['insert' => 4, 'update' => 16, 'delete' => 8] as $event => $bit) {
            if (($type & $bit) === $bit) {
                $events[] = $event;
            }
        }

        return $events;
    }
}
