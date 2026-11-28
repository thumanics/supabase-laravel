<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\Support;

use App\Platform\Provisioning\DatabaseProvisioner;
use App\Platform\Provisioning\ProvisioningException;
use RuntimeException;

/**
 * A cluster in memory: same contract and same refusals as the PostgreSQL
 * provisioner, plus counters and a way to make one call fail.
 */
class FakeDatabaseProvisioner implements DatabaseProvisioner
{
    /** @var array<string, string> role => password */
    public array $roles = [];

    /** @var array<string, string> database => owner */
    public array $databases = [];

    /** @var list<string> databases closed to PUBLIC */
    public array $secured = [];

    /** @var array<string, int> */
    public array $created = ['role' => 0, 'database' => 0];

    /** @var array<string, int> */
    public array $dropped = ['role' => 0, 'database' => 0];

    /** Method that throws once (then works), and the text of what it throws. */
    public ?string $failOn = null;

    public string $failWith = 'simulated failure';

    public bool $capable = true;

    /** @var list<array{0: string, 1: string, 2: string}> live, replacement, retired */
    public array $swapped = [];

    /** May a database be copied as a template (nobody connected to the source)? */
    public bool $copyable = false;

    /** @var list<array{0: string, 1: string}> source, target */
    public array $copied = [];

    /** @var list<string> databases that still let every role connect */
    public array $open = [];

    /** @var array<string, int|null> role => the connection limit it was given */
    public array $limits = [];

    /** @var array<string, list<string>> database => the extensions it was given */
    public array $extensions = [];

    /** @var array<string, string> database => label */
    public array $labels = [];

    /** @var array<string, int> database => minutes since it was created, when the cluster can tell */
    public array $ages = [];

    /** @var array<string, int> database => sessions connected */
    public array $sessions = [];

    /** Sessions of another role found on a database that has just been closed. */
    public int $intruders = 0;

    public function capable(): bool
    {
        return $this->capable;
    }

    public function databaseExists(string $database): bool
    {
        return isset($this->databases[$database]);
    }

    public function roleExists(string $role): bool
    {
        return isset($this->roles[$role]);
    }

    public function ensureRole(string $role, string $password, ?int $connectionLimit = null): void
    {
        $this->maybeFail(__FUNCTION__);
        $this->limits[$role] = $connectionLimit;

        if (! isset($this->roles[$role])) {
            $this->created['role']++;
        }

        $this->roles[$role] = $password;
    }

    public function ensureDatabase(string $database, string $owner): void
    {
        $this->maybeFail(__FUNCTION__);

        if (isset($this->databases[$database])) {
            if ($this->databases[$database] !== $owner) {
                throw new ProvisioningException('database_foreign', 'Database not owned by the role of the project.');
            }

            return;
        }

        $this->created['database']++;
        $this->databases[$database] = $owner;
    }

    public function secureDatabase(string $database, string $role, array $memberOf, array $extensions): void
    {
        $this->maybeFail(__FUNCTION__);
        $this->secured[] = $database;
        $this->extensions[$database] = $extensions;
    }

    /** @var list<string> roles that were granted the read-only SQL role */
    public array $readOnlyGranted = [];

    /** Does the cluster let the read-only role be granted? */
    public bool $readOnlyGrantable = true;

    public function grantReadOnlyRole(string $database, string $role): bool
    {
        if (! $this->readOnlyGrantable) {
            return false;
        }

        $this->readOnlyGranted[] = $role;

        return true;
    }

    public function copyDatabase(string $source, string $target, string $owner, string $sourceOwner): bool
    {
        $this->maybeFail(__FUNCTION__);

        if (! $this->copyable) {
            return false;
        }

        $this->created['database']++;
        $this->databases[$target] = $owner;
        $this->copied[] = [$source, $target];

        return true;
    }

    public function dropDatabase(string $database, string $owner): void
    {
        $this->maybeFail(__FUNCTION__);

        if (! isset($this->databases[$database])) {
            return;
        }

        if ($this->databases[$database] !== $owner) {
            throw new ProvisioningException('database_foreign', 'Database not owned by the role of the project.');
        }

        unset($this->databases[$database]);
        $this->dropped['database']++;
    }

    public function swapDatabases(string $live, string $replacement, string $retired, string $owner): void
    {
        $this->maybeFail(__FUNCTION__);

        if (($this->databases[$live] ?? null) !== $owner || ($this->databases[$replacement] ?? null) !== $owner) {
            throw new ProvisioningException('database_foreign', 'Database not owned by the role of the project.');
        }

        if (isset($this->databases[$retired])) {
            throw new ProvisioningException('database_exists', 'The retired name is taken.');
        }

        $this->databases[$retired] = $owner;
        $this->databases[$live] = $owner;
        unset($this->databases[$replacement]);
        $this->swapped[] = [$live, $replacement, $retired];
    }

    public function databasesOwnedBy(string $role): array
    {
        return array_keys(array_filter($this->databases, static fn (string $owner): bool => $owner === $role));
    }

    public function dropRole(string $role): void
    {
        $this->maybeFail(__FUNCTION__);

        // As PostgreSQL: a role that owns a database is not dropped.
        if ($this->databasesOwnedBy($role) !== []) {
            throw new ProvisioningException('drop_role', 'drop_role failed (SQLSTATE 2BP01).');
        }

        if (isset($this->roles[$role])) {
            unset($this->roles[$role]);
            $this->dropped['role']++;
        }
    }

    public function publicCanConnect(string $database): bool
    {
        return in_array($database, $this->open, true);
    }

    public function foreignSessions(string $database, string $role): int
    {
        return $this->intruders;
    }

    public function labelDatabase(string $database, string $label): void
    {
        $this->labels[$database] = $label;
    }

    public function strayDatabases(string $prefix): array
    {
        $strays = [];

        foreach ($this->databases as $database => $owner) {
            if ($owner === $database && preg_match('/^'.preg_quote($prefix, '/').'[a-z0-9]{16}\z/', $database) === 1) {
                $strays[] = ['name' => $database, 'label' => $this->labels[$database] ?? '', 'age_minutes' => $this->ages[$database] ?? null, 'sessions' => $this->sessions[$database] ?? 0];
            }
        }

        return $strays;
    }

    private function maybeFail(string $method): void
    {
        if ($this->failOn === $method) {
            $this->failOn = null;

            throw new RuntimeException($this->failWith);
        }
    }
}
