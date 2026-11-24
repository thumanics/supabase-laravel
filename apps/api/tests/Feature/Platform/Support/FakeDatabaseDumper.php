<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\Support;

use App\Platform\Backup\DatabaseDumper;
use Closure;
use RuntimeException;

/**
 * Databases in memory: a dump is the content of the database named by the
 * connection, a restore puts it back. Records every call with the role used.
 */
class FakeDatabaseDumper implements DatabaseDumper
{
    /** @var array<string, string> database => content */
    public array $contents = [];

    /** @var list<array{0: string, 1: string, 2: string, 3: bool}> action, database, username, clean */
    public array $calls = [];

    public bool $failRestore = false;

    /** Called in the middle of a restore. */
    public ?Closure $duringRestore = null;

    public function available(): bool
    {
        return true;
    }

    public function dump(array $connection, string $file, bool $schemaOnly = false): void
    {
        $this->calls[] = ['dump', $connection['database'], $connection['username'], $schemaOnly];
        file_put_contents($file, 'DUMP:'.($this->contents[$connection['database']] ?? ''));
    }

    public function restore(array $connection, string $file, bool $clean = false, bool $otherRole = false): void
    {
        $this->calls[] = ['restore', $connection['database'], $connection['username'], $clean];

        if ($this->duringRestore !== null) {
            ($this->duringRestore)();
        }

        if ($this->failRestore) {
            throw new RuntimeException('pg_restore failed: password='.$connection['password']);
        }

        $this->contents[$connection['database']] = substr((string) file_get_contents($file), 5);
    }
}
