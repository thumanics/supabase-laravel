<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

/**
 * What provisioning does in the PostgreSQL cluster. Every method is safe to
 * call again (a resumed operation never recreates what exists) and throws a
 * ProvisioningException whose message holds no secret.
 */
interface DatabaseProvisioner
{
    /** May the administration role create databases and roles? */
    public function capable(): bool;

    public function databaseExists(string $database): bool;

    public function roleExists(string $role): bool;

    /**
     * A login role without any cluster privilege, with this password (set
     * again when the role exists). Refuses a role that holds a privilege.
     *
     * @param  int|null  $connectionLimit  sessions the role may hold at once (null: no limit of its own)
     */
    public function ensureRole(string $role, string $password, ?int $connectionLimit = null): void;

    /** The database, owned by the role. Refuses an existing database owned by another role. */
    public function ensureDatabase(string $database, string $owner): void;

    /**
     * Closes the database to every other role (REVOKE ... FROM PUBLIC), makes
     * the role a member of the cluster roles that exist and creates the
     * extensions inside the database, in its schema `extensions` (on the
     * search_path of the database); `public.<name>` keeps one in `public`.
     *
     * @param  list<string>  $memberOf
     * @param  list<string>  $extensions
     */
    public function secureDatabase(string $database, string $role, array $memberOf, array $extensions): void;

    /**
     * Lets the role of a project switch to `supabase_read_only_user` (the
     * role of the read-only SQL of Studio) for its own database. True when the
     * role may now do it. Never throws, never fails provisioning: false (and a
     * warning in the log) when the role is exposed to another database, the
     * administration role lacks the privilege or the server cannot say.
     */
    public function grantReadOnlyRole(string $database, string $role): bool;

    /**
     * Copies $source into the new database $target (CREATE DATABASE ...
     * TEMPLATE, rows included), owned by $owner, closes it to PUBLIC at once
     * and hands what $sourceOwner owned inside the copy to $owner. Only when nobody else is connected to
     * the source (no session is ever ended): false, and nothing created,
     * otherwise.
     */
    public function copyDatabase(string $source, string $target, string $owner, string $sourceOwner): bool;

    /** Drops the database when it exists; refuses one that the role does not own. */
    public function dropDatabase(string $database, string $owner): void;

    /**
     * Puts $replacement in the place of $live: the sessions of both are
     * ended, $live is renamed $retired and $replacement takes its name.
     * Refuses databases the role does not own, and an existing $retired.
     */
    public function swapDatabases(string $live, string $replacement, string $retired, string $owner): void;

    /**
     * Names of the databases the role owns (the live one, and what a restore left).
     *
     * @return list<string>
     */
    public function databasesOwnedBy(string $role): array;

    /** Drops the role when it exists; refuses a role that holds a privilege. */
    public function dropRole(string $role): void;

    /** Can any role of the cluster connect to this database (CONNECT granted to PUBLIC)? */
    public function publicCanConnect(string $database): bool;

    /**
     * Client sessions connected to the database under a role that is neither
     * $role nor the administration role (revoking CONNECT ends no session).
     */
    public function foreignSessions(string $database, string $role): int;

    /** Writes the label of a database (its comment in the cluster), which strayDatabases() reads back. */
    public function labelDatabase(string $database, string $label): void;

    /**
     * The databases named <prefix> + 16 lower case letters or digits that a
     * role of the same name owns, with their label, their age when the
     * cluster lets it be read (null otherwise) and the sessions connected.
     *
     * @return list<array{name: string, label: string, age_minutes: int|null, sessions: int}>
     */
    public function strayDatabases(string $prefix): array;
}
