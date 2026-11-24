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

    /** @var list<string> databases that still let every role connect */
    public array $open = [];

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

    public function ensureRole(string $role, string $password): void
    {
        $this->maybeFail(__FUNCTION__);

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

    public function dropRole(string $role): void
    {
        $this->maybeFail(__FUNCTION__);

        if (isset($this->roles[$role])) {
            unset($this->roles[$role]);
            $this->dropped['role']++;
        }
    }

    public function publicCanConnect(string $database): bool
    {
        return in_array($database, $this->open, true);
    }

    private function maybeFail(string $method): void
    {
        if ($this->failOn === $method) {
            $this->failOn = null;

            throw new RuntimeException($this->failWith);
        }
    }
}
