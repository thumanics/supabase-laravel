<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;
use PDO;
use SupabaseLaravel\Rls\Support\RoleSettings;
use Throwable;

/**
 * Provisioning through the connection `platform_admin` (never the connection
 * of a project, never inside a transaction: CREATE DATABASE refuses one).
 *
 * Statements go straight to PDO: no query listener sees them, and a failure
 * is reported by a message written here (the SQLSTATE, plus the first line
 * of the server message except for role statements). The password of a role
 * is never sent: only its SCRAM-SHA-256 verifier is, so it does not appear
 * in the server log or in pg_stat_statements either.
 *
 * Identifiers are checked against a strict pattern, then double quoted.
 */
class PostgresDatabaseProvisioner implements DatabaseProvisioner
{
    public const CONNECTION = 'platform_admin';

    private const TARGET = 'platform_admin_target';

    /**
     * Hands every object one role owns in the current database to another
     * (tables with their own sequences, views, free sequences, routines,
     * types and schemas). Two quoted role names are put in with sprintf.
     *
     * The block runs as the administration role inside a database whose
     * content somebody else wrote: it looks nothing up outside pg_catalog
     * (search_path first, every function qualified), so no object of that
     * database can stand in for a built in one.
     */
    private const ADOPT = <<<'SQL'
        do $adopt$
        declare
            old_owner oid;
            new_owner name;
            item record;
        begin
            set local search_path = pg_catalog;
            old_owner := (select r.oid from pg_catalog.pg_roles r where r.rolname = %1$s);
            new_owner := %2$s;

            for item in
                select c.oid::regclass::text as name,
                       case c.relkind when 'v' then 'view' when 'm' then 'materialized view' when 'S' then 'sequence' when 'f' then 'foreign table' else 'table' end as kind
                from pg_catalog.pg_class c
                join pg_catalog.pg_namespace n on n.oid = c.relnamespace
                where c.relowner = old_owner and c.relkind in ('r', 'p', 'v', 'm', 'S', 'f')
                  and n.nspname <> 'information_schema' and n.nspname !~ '^pg_'
                  and not (c.relkind = 'S' and exists (
                      select 1 from pg_catalog.pg_depend d
                      where d.classid = 'pg_catalog.pg_class'::regclass and d.objid = c.oid and d.deptype in ('a', 'i')))
                order by (c.relkind = 'S'), c.oid
            loop
                execute pg_catalog.format('alter %%s %%s owner to %%I', item.kind, item.name, new_owner);
            end loop;

            for item in
                select p.oid::regprocedure::text as name
                from pg_catalog.pg_proc p
                join pg_catalog.pg_namespace n on n.oid = p.pronamespace
                where p.proowner = old_owner and n.nspname <> 'information_schema' and n.nspname !~ '^pg_'
            loop
                execute pg_catalog.format('alter routine %%s owner to %%I', item.name, new_owner);
            end loop;

            for item in
                select t.oid::regtype::text as name
                from pg_catalog.pg_type t
                join pg_catalog.pg_namespace n on n.oid = t.typnamespace
                where t.typowner = old_owner and n.nspname <> 'information_schema' and n.nspname !~ '^pg_'
                  and (t.typtype in ('e', 'd', 'r')
                       or (t.typtype = 'c' and exists (select 1 from pg_catalog.pg_class c where c.oid = t.typrelid and c.relkind = 'c')))
            loop
                execute pg_catalog.format('alter type %%s owner to %%I', item.name, new_owner);
            end loop;

            for item in
                select n.nspname as name
                from pg_catalog.pg_namespace n
                where n.nspowner = old_owner and n.nspname <> 'information_schema' and n.nspname !~ '^pg_'
            loop
                execute pg_catalog.format('alter schema %%I owner to %%I', item.name, new_owner);
            end loop;
        end
        $adopt$
        SQL;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly Config $config,
    ) {}

    public function capable(): bool
    {
        $row = $this->row('select (rolsuper or (rolcreatedb and rolcreaterole)) as capable from pg_catalog.pg_roles where rolname = current_user');

        return $row !== null && (bool) $row['capable'];
    }

    public function databaseExists(string $database): bool
    {
        return $this->row('select 1 as found from pg_catalog.pg_database where datname = ?', [$database]) !== null;
    }

    public function roleExists(string $role): bool
    {
        return $this->row('select 1 as found from pg_catalog.pg_roles where rolname = ?', [$role]) !== null;
    }

    public function ensureRole(string $role, string $password, ?int $connectionLimit = null): void
    {
        $name = $this->identifier($role);
        $verifier = $this->pdo()->quote(self::scramVerifier($password));
        $limit = $connectionLimit === null ? '' : ' connection limit '.max(1, $connectionLimit);

        if ($this->roleExists($role)) {
            $this->assertUnprivileged($role);
            $this->exec("alter role {$name} login{$limit} password {$verifier}", 'alter_role', detail: false);
            $this->holdRole($role);

            return;
        }

        $this->exec(
            "create role {$name} login nosuperuser nocreatedb nocreaterole noreplication nobypassrls{$limit} password {$verifier}",
            'create_role',
            detail: false,
        );
        $this->holdRole($role);
    }

    /**
     * Since PostgreSQL 16 a role with CREATEROLE only gets the ADMIN option on
     * the roles it creates: giving a database to one of them, or closing that
     * database, needs to be a member with SET and INHERIT. A superuser needs
     * nothing; before 16 CREATEROLE was enough.
     */
    private function holdRole(string $role): void
    {
        $row = $this->row(
            "select pg_catalog.current_setting('server_version_num')::int >= 160000 as modern,
                    (select rolsuper from pg_catalog.pg_roles where rolname = current_user) as superuser",
        );

        if ($row === null || ! (bool) $row['modern'] || (bool) $row['superuser']) {
            return;
        }

        // Never a role that holds cluster privileges: only the role of a project or of a branch.
        $this->assertUnprivileged($role);

        $this->exec('grant '.$this->identifier($role).' to current_user with inherit true, set true', 'hold_role');
    }

    public function ensureDatabase(string $database, string $owner): void
    {
        $name = $this->identifier($database);
        $role = $this->identifier($owner);

        if ($this->databaseExists($database)) {
            $this->assertOwner($database, $owner);

            return;
        }

        // A creation resumed after the role step: the role may not be held yet.
        $this->holdRole($owner);

        $template = (string) $this->config->get('projects.provisioning.template', '');
        $suffix = $template === '' ? '' : ' template '.$this->identifier($template);

        $this->exec("create database {$name} owner {$role}{$suffix}", 'create_database');
    }

    /**
     * The extensions go to the schema `extensions`, owned by the role of the
     * project, as Supabase lays a database out (advisor rule
     * extension_in_public): USAGE for the RLS roles, and `extensions` on the
     * search_path of the database (the API sets the same one at connection
     * time, config/database.php). `public.<name>` keeps an extension in
     * `public`: the copy of a database that still has it there (a branch),
     * whose dump names its types `public.<type>`. An extension that already
     * exists (from a template) is not moved: the migrations move those the
     * role may. A USAGE the administration role may not grant (a schema that
     * came with a template) is left as it is.
     */
    public function secureDatabase(string $database, string $role, array $memberOf, array $extensions): void
    {
        $name = $this->identifier($database);
        $login = $this->identifier($role);

        $this->assertOwner($database, $role);
        $this->exec("revoke all on database {$name} from public", 'revoke_public');
        $this->exec("grant connect on database {$name} to {$login}", 'grant_connect');

        foreach ($memberOf as $group) {
            if ($group !== $role && $this->roleExists($group)) {
                $this->exec('grant '.$this->identifier($group)." to {$login}", 'grant_membership');
                $this->recordRoleTimeouts($database, $group);
            }
        }

        $this->exec("alter database {$name} set search_path = \"\$user\", public, extensions", 'search_path');

        $groups = [];

        foreach (['anon', 'authenticated', 'service'] as $key) {
            $group = (string) $this->config->get("rls.roles.{$key}", $key === 'service' ? 'service_role' : $key);

            if ($this->roleExists($group)) {
                $groups[] = $this->identifier($group);
            }
        }

        $grant = $groups === [] ? '' : 'begin grant usage on schema extensions to '.implode(', ', $groups).'; exception when insufficient_privilege then null; end;';
        $statements = ["do \$schema\$ begin create schema if not exists extensions authorization {$login}; {$grant} end \$schema\$"];

        foreach ($extensions as $extension) {
            [$schema, $extension] = str_starts_with($extension, 'public.') ? ['public', substr($extension, 7)] : ['extensions', $extension];
            $statements[] = 'create extension if not exists '.$this->extension($extension).' schema '.$schema;
        }

        $this->inDatabase($database, 'create_extension', $statements);
    }

    /**
     * Makes the role of a project a member of `supabase_read_only_user`
     * (NOLOGIN, BYPASSRLS, pg_read_all_data, default_transaction_read_only),
     * WITH INHERIT FALSE, SET TRUE on PostgreSQL 16+: the role may SET ROLE to
     * it, which Studio > SQL does in read mode, and gains nothing by itself.
     *
     * Why this does not open other projects: pg_read_all_data grants SELECT on
     * the tables of the database a session is connected to, never of another
     * one (a session lives in a single database). A project role can only
     * connect to its own database because secureDatabase() revokes CONNECT
     * from PUBLIC and grants it to that role alone. That is verified here, not
     * assumed: the grant is refused (and logged) while the role may CONNECT to
     * ANY other database of the cluster that allows connections (typically
     * `postgres` or `template1`, which PUBLIC may open on a default cluster),
     * because there the role would read everything through the membership.
     * Close them (REVOKE CONNECT ON DATABASE ... FROM PUBLIC) to enable it.
     * The check holds at grant time: afterwards isolation relies on the rest
     * of provisioning (revoke from PUBLIC right after CREATE DATABASE, the
     * `cluster_open` check before each creation, `assertAlone` for branches).
     * Only the secure step of a creation calls it: existing projects and the
     * roles of branches get no grant.
     *
     * The cluster role is created when missing, as far as the administration
     * role may (BYPASSRLS and pg_read_all_data need a superuser): every step
     * that lacks a privilege only warns. Dropping the role of a project
     * removes its membership with it.
     */
    public function grantReadOnlyRole(string $database, string $role): bool
    {
        try {
            $this->identifier($database);
            $this->identifier($role);
            $this->assertUnprivileged($role);

            $exposed = $this->connectableElsewhere($database, $role);

            if ($exposed !== []) {
                logger()->warning('supabase_read_only_user not granted to a project role: it may connect to other databases.', [
                    'role' => $role,
                    'databases' => $exposed,
                ]);

                return false;
            }

            if (! $this->ensureReadOnlyRole()) {
                return false;
            }

            if ($this->row("select 1 as found where pg_catalog.pg_has_role(?::name, 'supabase_read_only_user', 'MEMBER')", [$role]) !== null) {
                return true;
            }

            $modern = (int) ($this->row("select pg_catalog.current_setting('server_version_num')::int as version")['version'] ?? 0) >= 160000;
            $this->exec(
                'grant supabase_read_only_user to '.$this->identifier($role).($modern ? ' with inherit false, set true' : ''),
                'grant_read_only_role',
            );

            return true;
        } catch (Throwable $e) {
            logger()->warning('supabase_read_only_user not granted to a project role.', ['role' => $role, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * The databases other than $database that allow connections and that
     * $role may open.
     *
     * @return list<string>
     */
    protected function connectableElsewhere(string $database, string $role): array
    {
        $statement = $this->pdo()->prepare(
            "select d.datname from pg_catalog.pg_database d
             where d.datallowconn and d.datname <> ? and pg_catalog.has_database_privilege(?::name, d.oid, 'CONNECT')
             order by d.datname",
        );
        $statement->execute([$database, $role]);

        return array_values(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * The cluster role, created when missing and completed as far as the
     * administration role may. True when it exists afterwards.
     */
    private function ensureReadOnlyRole(): bool
    {
        if ($this->roleExists('supabase_read_only_user')) {
            return true;
        }

        $statements = [
            'create role supabase_read_only_user nologin bypassrls' => 'create role supabase_read_only_user nologin',
            'grant pg_read_all_data to supabase_read_only_user' => null,
            'alter role supabase_read_only_user set default_transaction_read_only = on' => null,
        ];

        foreach ($statements as $statement => $fallback) {
            try {
                $this->pdo()->exec($statement);
            } catch (Throwable $e) {
                if ($this->state($e) !== '42501') {
                    throw new ProvisioningException('read_only_role', 'read_only_role failed (SQLSTATE '.$this->state($e).').');
                }

                try {
                    if ($fallback !== null) {
                        $this->pdo()->exec($fallback);
                    }
                } catch (Throwable) {
                    logger()->warning('supabase_read_only_user could not be created (needs CREATEROLE).');

                    return false;
                }

                logger()->warning('A privilege is missing to complete supabase_read_only_user (BYPASSRLS, pg_read_all_data or default_transaction_read_only need a superuser).');
            }
        }

        return true;
    }

    public function copyDatabase(string $source, string $target, string $owner, string $sourceOwner): bool
    {
        $sourceName = $this->identifier($source);
        $targetName = $this->identifier($target);
        $role = $this->identifier($owner);
        $this->identifier($sourceOwner);

        $this->assertOwner($source, $sourceOwner);

        if ($this->databaseExists($target)) {
            throw new ProvisioningException('database_exists', "Database {$target} already exists.");
        }

        $busy = $this->row('select count(*) as sessions from pg_catalog.pg_stat_activity where datname = ? and pid <> pg_backend_pid()', [$source]);

        if ((int) ($busy['sessions'] ?? 1) > 0) {
            return false;
        }

        try {
            $this->exec("create database {$targetName} owner {$role} template {$sourceName}", 'copy_database');
        } catch (ProvisioningException) {
            // Somebody connected meanwhile (SQLSTATE 55006): the caller takes the other way.
            return false;
        }

        try {
            // Closed before anything else: a new database lets every role connect.
            $this->exec("revoke all on database {$targetName} from public", 'revoke_public');
            // What the copy holds still belongs to the role of the source:
            // handed over object by object (REASSIGN OWNED would also move
            // the databases that role owns, the source itself included).
            $this->inDatabase($target, 'adopt_objects', [sprintf(self::ADOPT, $this->pdo()->quote($sourceOwner), $this->pdo()->quote($owner))]);
        } catch (ProvisioningException $e) {
            $this->exec("drop database if exists {$targetName} with (force)", 'drop_database');

            throw $e;
        }

        return true;
    }

    /**
     * The timeouts of an RLS role (`rls.role_timeouts`: anon 3s,
     * authenticated 8s) for this database only: `alter role ... in database
     * ... set ...`, what the package migration cannot do as the role of the
     * project. An administration role that may not alter the cluster role
     * (no ADMIN on it) leaves them unrecorded: the `rls` middleware applies
     * them on every switch of role anyway, so provisioning goes on.
     */
    private function recordRoleTimeouts(string $database, string $group): void
    {
        $key = RoleSettings::keyOf($this->config, $group);

        if ($key === null) {
            return;
        }

        foreach (RoleSettings::of($this->config, $key) as $setting => $value) {
            try {
                $this->pdo()->exec(sprintf(
                    'alter role %s in database %s set %s = %s',
                    $this->identifier($group),
                    $this->identifier($database),
                    $setting,
                    "'".$value."'",
                ));
            } catch (Throwable $e) {
                if ($this->state($e) !== '42501') {
                    throw new ProvisioningException('role_timeouts', 'role_timeouts failed (SQLSTATE '.$this->state($e).').');
                }
            }
        }
    }

    /**
     * Runs statements inside $database, as the administration role.
     *
     * @param  list<string>  $statements
     */
    private function inDatabase(string $database, string $action, array $statements): void
    {
        $connection = array_merge((array) $this->config->get('database.connections.'.self::CONNECTION), ['database' => $database]);

        try {
            $this->db->connectUsing(self::TARGET, $connection, true);
            $pdo = $this->db->connection(self::TARGET)->getPdo();

            foreach ($statements as $statement) {
                $this->exec($statement, $action, $pdo);
            }
        } catch (ProvisioningException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ProvisioningException($action, $action.' failed: the new database could not be reached.');
        } finally {
            $this->db->purge(self::TARGET);
        }
    }

    public function dropDatabase(string $database, string $owner): void
    {
        $name = $this->identifier($database);

        if (! $this->databaseExists($database)) {
            return;
        }

        $this->assertOwner($database, $owner);
        $this->exec("drop database {$name} with (force)", 'drop_database');
    }

    public function swapDatabases(string $live, string $replacement, string $retired, string $owner): void
    {
        $liveName = $this->identifier($live);
        $replacementName = $this->identifier($replacement);
        $retiredName = $this->identifier($retired);

        $this->assertOwner($live, $owner);
        $this->assertOwner($replacement, $owner);

        if ($this->databaseExists($retired)) {
            throw new ProvisioningException('database_exists', "Database {$retired} already exists.");
        }

        // A database cannot be renamed while a session is connected to it.
        $this->row(
            'select count(pg_terminate_backend(pid)) as ended from pg_catalog.pg_stat_activity where datname in (?, ?) and pid <> pg_backend_pid()',
            [$live, $replacement],
        );

        $this->exec("alter database {$liveName} rename to {$retiredName}", 'rename_database');

        try {
            $this->exec("alter database {$replacementName} rename to {$liveName}", 'rename_database');
        } catch (ProvisioningException $e) {
            // The project keeps the database it had.
            $this->exec("alter database {$retiredName} rename to {$liveName}", 'rename_database');

            throw $e;
        }
    }

    public function databasesOwnedBy(string $role): array
    {
        $row = $this->row(
            "select coalesce(string_agg(d.datname, ',' order by d.datname), '') as names
             from pg_catalog.pg_database d join pg_catalog.pg_roles r on r.oid = d.datdba where r.rolname = ?",
            [$role],
        );

        return array_values(array_filter(explode(',', (string) ($row['names'] ?? '')), static fn (string $name): bool => $name !== ''));
    }

    public function dropRole(string $role): void
    {
        $name = $this->identifier($role);

        if (! $this->roleExists($role)) {
            return;
        }

        $this->assertUnprivileged($role);
        $this->exec("drop role {$name}", 'drop_role');
    }

    public function publicCanConnect(string $database): bool
    {
        return $this->row(
            "select 1 as found from pg_catalog.pg_database d, aclexplode(coalesce(d.datacl, acldefault('d', d.datdba))) a
             where d.datname = ? and a.grantee = 0 and a.privilege_type = 'CONNECT'",
            [$database],
        ) !== null;
    }

    public function foreignSessions(string $database, string $role): int
    {
        $this->identifier($database);
        $this->identifier($role);

        // The kind of backend of somebody else's session is hidden (NULL) from a role
        // without pg_read_all_stats: such a session counts. Workers have no role.
        $row = $this->row(
            "select count(*) as sessions from pg_catalog.pg_stat_activity
             where datname = ? and pid <> pg_backend_pid() and usename is not null
               and (backend_type is null or backend_type = 'client backend')
               and usename <> ? and usename <> current_user",
            [$database, $role],
        );

        return (int) ($row['sessions'] ?? 1);
    }

    public function labelDatabase(string $database, string $label): void
    {
        $this->exec('comment on database '.$this->identifier($database).' is '.$this->pdo()->quote($label), 'label_database');
    }

    public function strayDatabases(string $prefix): array
    {
        if (preg_match('/^[a-z_][a-z0-9_]{0,30}\z/', $prefix) !== 1) {
            throw new ProvisioningException('invalid_prefix', 'The prefix of the databases must be a short lower case identifier.');
        }

        try {
            $statement = $this->pdo()->prepare(
                "select d.oid as oid, d.datname as name, coalesce(pg_catalog.shobj_description(d.oid, 'pg_database'), '') as label,
                        (select count(*) from pg_catalog.pg_stat_activity a where a.datname = d.datname) as sessions
                 from pg_catalog.pg_database d join pg_catalog.pg_roles r on r.oid = d.datdba
                 where r.rolname = d.datname and d.datname ~ ? order by d.datname",
            );
            $statement->execute(['^'.$prefix.'[a-z0-9]{16}$']);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (ProvisioningException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ProvisioningException('catalog_unreadable', 'The cluster catalog could not be read (SQLSTATE '.$this->state($e).').');
        }

        $strays = [];

        foreach ($rows as $row) {
            try {
                // The files of the database: readable by a superuser (or a role granted pg_stat_file) only.
                $age = $this->row(
                    "select floor(extract(epoch from now() - (pg_catalog.pg_stat_file('base/' || ?::text || '/PG_VERSION')).modification) / 60) as minutes",
                    [(string) $row['oid']],
                );
            } catch (ProvisioningException) {
                $age = null;
            }

            $strays[] = [
                'name' => (string) $row['name'],
                'label' => (string) $row['label'],
                'age_minutes' => is_numeric($age['minutes'] ?? null) ? max(0, (int) $age['minutes']) : null,
                'sessions' => (int) $row['sessions'],
            ];
        }

        return $strays;
    }

    /**
     * What PostgreSQL stores for a password (RFC 5803). The password is ASCII
     * (random hexadecimal), so no SASLprep is needed.
     */
    public static function scramVerifier(string $password): string
    {
        $salt = random_bytes(16);
        $iterations = 4096;
        $salted = hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
        $stored = hash('sha256', hash_hmac('sha256', 'Client Key', $salted, true), true);
        $server = hash_hmac('sha256', 'Server Key', $salted, true);

        return 'SCRAM-SHA-256$'.$iterations.':'.base64_encode($salt).'$'.base64_encode($stored).':'.base64_encode($server);
    }

    private function assertOwner(string $database, string $owner): void
    {
        $row = $this->row(
            'select r.rolname as owner from pg_catalog.pg_database d join pg_catalog.pg_roles r on r.oid = d.datdba where d.datname = ?',
            [$database],
        );

        if ($row === null || $row['owner'] !== $owner) {
            throw new ProvisioningException('database_foreign', "Database {$database} is not owned by the role of the project: left untouched.");
        }
    }

    private function assertUnprivileged(string $role): void
    {
        $row = $this->row(
            'select (rolsuper or rolcreatedb or rolcreaterole or rolreplication or rolbypassrls) as privileged from pg_catalog.pg_roles where rolname = ?',
            [$role],
        );

        if ($row !== null && (bool) $row['privileged']) {
            throw new ProvisioningException('role_privileged', "Role {$role} holds cluster privileges: it is not the role of a project, left untouched.");
        }
    }

    private function identifier(string $name): string
    {
        if (! ProjectNames::isIdentifier($name)) {
            throw new ProvisioningException('invalid_identifier', 'Refused identifier: lower case letters, digits and underscores only.');
        }

        return '"'.$name.'"';
    }

    /** An extension name: as an identifier, plus the hyphen of `uuid-ossp`. */
    private function extension(string $name): string
    {
        if (preg_match('/^[a-z_][a-z0-9_-]{0,62}$/', $name) !== 1) {
            throw new ProvisioningException('invalid_identifier', 'Refused extension name.');
        }

        return '"'.$name.'"';
    }

    private function pdo(): PDO
    {
        try {
            return $this->db->connection(self::CONNECTION)->getPdo();
        } catch (Throwable $e) {
            // Typically the administration role has no CONNECT on the registry
            // once it is closed to PUBLIC: said plainly, not "catalog unreadable".
            $database = (string) $this->config->get('database.connections.'.self::CONNECTION.'.database', '');

            throw new ProvisioningException(
                'admin_unreachable',
                "The administration connection could not be opened on database {$database} (SQLSTATE ".$this->state($e).'): '
                .'grant CONNECT on it to the role of PLATFORM_ADMIN_DB_USERNAME, or set PLATFORM_ADMIN_DB_DATABASE to a database that role may open.',
            );
        }
    }

    /**
     * @param  list<string>  $bindings
     * @return array<string, mixed>|null
     */
    private function row(string $sql, array $bindings = []): ?array
    {
        try {
            $statement = $this->pdo()->prepare($sql);
            $statement->execute($bindings);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
        } catch (ProvisioningException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ProvisioningException('catalog_unreadable', 'The cluster catalog could not be read (SQLSTATE '.$this->state($e).').');
        }

        return is_array($row) ? $row : null;
    }

    private function exec(string $sql, string $action, ?PDO $pdo = null, bool $detail = true): void
    {
        try {
            ($pdo ?? $this->pdo())->exec($sql);
        } catch (ProvisioningException $e) {
            throw $e;
        } catch (Throwable $e) {
            $message = "{$action} failed (SQLSTATE ".$this->state($e).')';

            if ($detail) {
                // "SQLSTATE[42P04]: Duplicate database: 7 ERROR:  database ... already exists": the
                // server's own first line, which never quotes the statement.
                $line = trim((string) preg_replace('/^.*?ERROR:\s*/s', '', strtok($e->getMessage(), "\n") ?: ''));
                $message .= $line === '' ? '' : ': '.mb_substr($line, 0, 300);
            }

            throw new ProvisioningException($action, $message.'.');
        }
    }

    private function state(Throwable $e): string
    {
        $code = (string) $e->getCode();

        return preg_match('/^[0-9A-Z]{5}$/', $code) === 1 ? $code : 'unknown';
    }
}
