<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;
use PDO;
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

    public function ensureRole(string $role, string $password): void
    {
        $name = $this->identifier($role);
        $verifier = $this->pdo()->quote(self::scramVerifier($password));

        if ($this->roleExists($role)) {
            $this->assertUnprivileged($role);
            $this->exec("alter role {$name} login password {$verifier}", 'alter_role', detail: false);

            return;
        }

        $this->exec(
            "create role {$name} login nosuperuser nocreatedb nocreaterole noreplication nobypassrls password {$verifier}",
            'create_role',
            detail: false,
        );
    }

    public function ensureDatabase(string $database, string $owner): void
    {
        $name = $this->identifier($database);
        $role = $this->identifier($owner);

        if ($this->databaseExists($database)) {
            $this->assertOwner($database, $owner);

            return;
        }

        $template = (string) $this->config->get('projects.provisioning.template', '');
        $suffix = $template === '' ? '' : ' template '.$this->identifier($template);

        $this->exec("create database {$name} owner {$role}{$suffix}", 'create_database');
    }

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
            }
        }

        if ($extensions === []) {
            return;
        }

        $statements = array_map(
            fn (string $extension): string => 'create extension if not exists '.$this->identifier($extension),
            $extensions,
        );

        $connection = array_merge((array) $this->config->get('database.connections.'.self::CONNECTION), ['database' => $database]);

        try {
            $this->db->connectUsing(self::TARGET, $connection, true);
            $pdo = $this->db->connection(self::TARGET)->getPdo();

            foreach ($statements as $statement) {
                $this->exec($statement, 'create_extension', $pdo);
            }
        } catch (ProvisioningException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ProvisioningException('create_extension', 'create_extension failed: the new database could not be reached.');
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

    private function pdo(): PDO
    {
        return $this->db->connection(self::CONNECTION)->getPdo();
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
        } catch (Throwable $e) {
            throw new ProvisioningException('catalog_unreadable', 'The cluster catalog could not be read (SQLSTATE '.$this->state($e).').');
        }

        return is_array($row) ? $row : null;
    }

    private function exec(string $sql, string $action, ?PDO $pdo = null, bool $detail = true): void
    {
        try {
            ($pdo ?? $this->pdo())->exec($sql);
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
