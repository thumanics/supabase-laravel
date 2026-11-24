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
     */
    public function ensureRole(string $role, string $password): void;

    /** The database, owned by the role. Refuses an existing database owned by another role. */
    public function ensureDatabase(string $database, string $owner): void;

    /**
     * Closes the database to every other role (REVOKE ... FROM PUBLIC), makes
     * the role a member of the cluster roles that exist and creates the
     * extensions inside the database.
     *
     * @param  list<string>  $memberOf
     * @param  list<string>  $extensions
     */
    public function secureDatabase(string $database, string $role, array $memberOf, array $extensions): void;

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
}
