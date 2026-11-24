<?php

declare(strict_types=1);

namespace App\Projects;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;

/**
 * The limit of accounts of a project, enforced by its own database: a
 * BEFORE INSERT trigger on `users` that counts under an advisory lock (two
 * inserts at once cannot both pass) and refuses beyond `max_users`, whatever
 * inserts (Eloquent, the REST layer, plain SQL). The limit is a row of
 * `_platform.limits`, written here by the platform when the project is
 * migrated, when its limits change and at each usage collection.
 *
 * Known limit: the role of a project owns its database, hence the table and
 * the trigger. Who can run arbitrary SQL as that role can remove the trigger;
 * it comes back with the next migration or usage collection. The schema
 * `_platform` is closed to PUBLIC (the API roles neither read nor write it).
 */
class ProjectUserGuard
{
    /** SQLSTATE raised by the trigger. */
    public const SQLSTATE = 'PLU01';

    /** What the lock is named after, with the database (advisory locks are per database). */
    public const LOCK = 'project-max-users:';

    private const TRIGGER = 'platform_max_users';

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ProjectContext $context,
    ) {}

    /** Writes the limit of the project into its database (entered for that). */
    public function sync(Project $project): void
    {
        $max = $project->limits['max_users'] ?? null;

        $this->context->run($project, fn () => $this->install(is_int($max) ? $max : null));
    }

    /**
     * On the database being served: the trigger and the limit (null: no
     * limit; nothing is created for a database that never had one).
     */
    public function install(?int $max): void
    {
        $db = $this->db->connection();

        if ($db->getDriverName() !== 'pgsql') {
            return;
        }

        $state = $db->selectOne(
            "select to_regclass('public.users') is not null as users,
                    to_regclass('_platform.limits') is not null as limits,
                    exists (select 1 from pg_catalog.pg_trigger where tgname = ? and tgrelid = to_regclass('public.users')) as guarded",
            [self::TRIGGER],
        );

        if ($state === null || ! $state->users) {
            return;
        }

        if ($max === null) {
            if ($state->limits) {
                $db->statement("delete from _platform.limits where key = 'max_users'");
            }

            return;
        }

        if (! $state->limits || ! $state->guarded) {
            $this->create($db);
        }

        $db->statement(
            "insert into _platform.limits (key, value) values ('max_users', ?) on conflict (key) do update set value = excluded.value",
            [$max],
        );
    }

    /** Takes the lock of the count for the current transaction (the one the trigger takes). */
    public static function lock(Connection $db): void
    {
        if ($db->getDriverName() === 'pgsql') {
            $db->select('select pg_advisory_xact_lock(hashtext(? || current_database()))', [self::LOCK]);
        }
    }

    /** The refusal of the trigger, as the limit it is. */
    public static function translate(QueryException $e): QueryException|ProjectLimitReached
    {
        return (string) $e->getCode() === self::SQLSTATE ? new ProjectLimitReached('max_users') : $e;
    }

    private function create(Connection $db): void
    {
        $lock = self::LOCK;
        $state = self::SQLSTATE;
        $trigger = self::TRIGGER;

        $db->unprepared(<<<SQL
            create schema if not exists _platform;
            revoke all on schema _platform from public;
            create table if not exists _platform.limits (key text primary key, value bigint not null);
            revoke all on table _platform.limits from public;

            create or replace function _platform.enforce_max_users() returns trigger
            language plpgsql security definer set search_path = pg_catalog as \$guard\$
            declare
                allowed bigint;
            begin
                select value into allowed from _platform.limits where key = 'max_users';

                if allowed is null then
                    return new;
                end if;

                perform pg_advisory_xact_lock(hashtext('{$lock}' || current_database()));

                if (select count(*) from public.users) >= allowed then
                    raise exception 'project_limit_reached: max_users' using errcode = '{$state}';
                end if;

                return new;
            end
            \$guard\$;

            drop trigger if exists {$trigger} on public.users;
            create trigger {$trigger} before insert on public.users
                for each row execute function _platform.enforce_max_users();
            SQL);
    }
}
