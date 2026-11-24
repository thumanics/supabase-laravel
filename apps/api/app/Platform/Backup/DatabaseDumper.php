<?php

declare(strict_types=1);

namespace App\Platform\Backup;

/**
 * Dumps and restores ONE database, with the coordinates given (those of the
 * project, never the administration role). PostgreSQL: pg_dump / pg_restore
 * (PgDumper); the tests use a fake when the tools are missing.
 */
interface DatabaseDumper
{
    /** Are the tools there? */
    public function available(): bool;

    /**
     * @param  array{host: string, port: string, database: string, username: string, password: string}  $connection
     * @param  bool  $schemaOnly  the definitions without any row (a branch that copies no personal data)
     */
    public function dump(array $connection, string $file, bool $schemaOnly = false): void;

    /**
     * @param  array{host: string, port: string, database: string, username: string, password: string}  $connection
     * @param  bool  $clean  drop what the dump recreates first (restore over a database that holds data)
     * @param  bool  $otherRole  the role that restores is not the one that was dumped (a branch): NO privilege
     *                           is restored (neither the grants nor the default privileges of the dumped
     *                           role); the caller gives the rights it wants once the copy is whole
     */
    public function restore(array $connection, string $file, bool $clean = false, bool $otherRole = false): void;
}
