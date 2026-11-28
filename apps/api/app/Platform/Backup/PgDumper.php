<?php

declare(strict_types=1);

namespace App\Platform\Backup;

use Illuminate\Contracts\Config\Repository as Config;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * pg_dump (custom format) and pg_restore. The password travels in the
 * environment of the child process (PGPASSWORD), never on its command line;
 * objects are restored without their owner, so they belong to the role that
 * restores (the role of the project), WITH their grants and policies (the
 * rights of anon, authenticated and service_role on the tables), in one
 * transaction.
 */
class PgDumper implements DatabaseDumper
{
    public function __construct(private readonly Config $config) {}

    public function available(): bool
    {
        return $this->binary('pg_dump') !== null && $this->binary('pg_restore') !== null;
    }

    public function dump(array $connection, string $file, bool $schemaOnly = false): void
    {
        $this->run('pg_dump', [
            '--format=custom',
            '--no-owner',
            ...($schemaOnly ? ['--schema-only'] : []),
            '--file='.$file,
            ...$this->target($connection),
        ], $connection);
    }

    public function restore(array $connection, string $file, bool $clean = false, bool $otherRole = false): void
    {
        // Extensions belong to the administration role, which creates them
        // with the database: the role of the project restores everything but
        // them (it could neither create, drop nor comment an extension), nor
        // their schema `extensions`, made with the database as well
        // (secureDatabase): created again it would fail, dropped by --clean
        // it would take the extensions with it.
        $list = $file.'.list';
        $entries = preg_split('/\R/', $this->run('pg_restore', ['--list', $file], $connection)) ?: [];
        $skipped = $otherRole ? 'EXTENSION - |COMMENT - EXTENSION |SCHEMA - extensions |DEFAULT ACL ' : 'EXTENSION - |COMMENT - EXTENSION |SCHEMA - extensions ';
        $kept = array_filter($entries, static fn (string $line): bool => preg_match('/^\d+; \d+ \d+ ('.$skipped.')/', $line) !== 1);

        if (file_put_contents($list, implode("\n", $kept)."\n") === false) {
            throw new RuntimeException('The list of the objects to restore could not be written.');
        }

        try {
            $this->run('pg_restore', [
                '--no-owner',
                // All or nothing: a restore that fails leaves the database as it was.
                '--single-transaction',
                '--exit-on-error',
                '--use-list='.$list,
                // A branch: no grant comes with the copy, its creator gives them afterwards.
                ...($otherRole ? ['--no-privileges'] : []),
                ...($clean ? ['--clean', '--if-exists'] : []),
                ...$this->target($connection),
                $file,
            ], $connection);
        } finally {
            @unlink($list);
        }
    }

    /**
     * @param  array{host: string, port: string, database: string, username: string, password: string}  $connection
     * @return list<string>
     */
    private function target(array $connection): array
    {
        return [
            '--host='.$connection['host'],
            '--port='.$connection['port'],
            '--username='.$connection['username'],
            '--no-password',
            '--dbname='.$connection['database'],
        ];
    }

    /**
     * @param  list<string>  $arguments
     * @param  array{host: string, port: string, database: string, username: string, password: string}  $connection
     */
    private function run(string $tool, array $arguments, array $connection): string
    {
        $binary = $this->binary($tool);

        if ($binary === null) {
            throw new RuntimeException("{$tool} was not found: set PROJECTS_BACKUP_BIN_PATH (or DB_DUMP_BINARY_PATH).");
        }

        $process = new Process([$binary, ...$arguments], null, ['PGPASSWORD' => $connection['password']]);
        $process->setTimeout((float) max(1, (int) $this->config->get('projects.backup.timeout', 3600)));
        $process->run();

        if (! $process->isSuccessful()) {
            // The tools never print the password; the caller masks what it knows anyway.
            $error = trim($process->getErrorOutput()) ?: trim($process->getOutput());

            throw new RuntimeException("{$tool} failed (exit code ".$process->getExitCode().'): '.mb_substr($error, 0, 500));
        }

        return $process->getOutput();
    }

    private function binary(string $tool): ?string
    {
        $directory = (string) ($this->config->get('projects.backup.bin_path') ?: $this->config->get('database.connections.pgsql.dump.dump_binary_path', ''));
        $directory = rtrim($directory, '/\\');

        if ($directory !== '') {
            foreach ([$tool, $tool.'.exe'] as $name) {
                if (is_file($directory.DIRECTORY_SEPARATOR.$name)) {
                    return $directory.DIRECTORY_SEPARATOR.$name;
                }
            }

            return null;
        }

        return (new ExecutableFinder)->find($tool);
    }
}
