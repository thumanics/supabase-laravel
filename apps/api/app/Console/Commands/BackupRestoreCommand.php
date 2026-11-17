<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use SupabaseLaravel\Sync\Journal\Epoch;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Restore the PostgreSQL dump of a backup archive (spatie/laravel-backup,
 * `backup:run`) into a database, with psql. The procedure, the checks and
 * the drills are documented in docs/RESTAURATION.md.
 *
 *   php artisan backup:restore --list
 *   php artisan backup:restore latest --database=app_restore_2026_10_23
 *   php artisan backup:restore 2026-10-23-02-00-00.zip --database=app_restore --drop
 *   php artisan backup:restore latest --force          # into the CURRENT database
 *
 * The target is never the current database of the connection unless
 * `--force` is given: the dump is a plain SQL file that creates the schema
 * and the tables, so restoring it over a live database first drops every
 * schema the dump creates (public included). Without `--force` the target
 * is created when it does not exist (`--drop` recreates it) and the dump is
 * applied in a single transaction (`psql --single-transaction
 * -v ON_ERROR_STOP=1`): a failure leaves the target empty, never half
 * restored.
 */
class BackupRestoreCommand extends Command
{
    protected $signature = 'backup:restore
        {archive? : File name of the archive on the backup disk, or "latest"}
        {--disk= : Backup disk (default: the first of backup.backup.destination.disks)}
        {--database= : Target database, created when missing (default: the current one, which needs --force)}
        {--drop : Drop the target database first when it exists (never the current one)}
        {--force : Allow restoring INTO the current database of the connection (its schemas are dropped first)}
        {--list : List the archives of the backup disk and exit}';

    protected $description = 'Restore the database dump of a backup archive into a database (docs/RESTAURATION.md)';

    public function handle(): int
    {
        $diskName = $this->diskName();
        $disk = Storage::disk($diskName);
        $archives = $this->archives($disk);

        if ((bool) $this->option('list') || $this->argument('archive') === null) {
            $this->listArchives($diskName, $archives);

            return $archives === [] ? self::FAILURE : self::SUCCESS;
        }

        $archive = (string) $this->argument('archive');

        if ($archive === 'latest') {
            if ($archives === []) {
                $this->error("No archive on disk [{$diskName}].");

                return self::FAILURE;
            }

            $archive = $archives[0];
        }

        $path = $this->archivePath($disk, $archive);

        if ($path === null) {
            $this->error("Archive [{$archive}] not found on disk [{$diskName}].");

            return self::FAILURE;
        }

        $connection = (string) config('database.default');
        /** @var array<string, mixed> $settings */
        $settings = (array) config("database.connections.{$connection}");

        if (($settings['driver'] ?? null) !== 'pgsql') {
            $this->error("Connection [{$connection}] is not PostgreSQL.");

            return self::FAILURE;
        }

        $current = (string) ($settings['database'] ?? '');
        $target = (string) ($this->option('database') ?: $current);
        $intoCurrent = $target === $current;

        if ($intoCurrent && ! (bool) $this->option('force')) {
            $this->error("Refusing to restore into the current database [{$current}]: pass --database=<other> or --force.");

            return self::FAILURE;
        }

        if ($intoCurrent && (bool) $this->option('drop')) {
            $this->error('--drop never applies to the current database.');

            return self::FAILURE;
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $target) !== 1) {
            $this->error("Invalid database name [{$target}].");

            return self::FAILURE;
        }

        if ($intoCurrent && $this->input->isInteractive() && ! $this->confirm("Every schema of [{$current}] will be dropped and replaced by the archive. Continue?")) {
            return self::FAILURE;
        }

        $temporary = (new TemporaryDirectory(storage_path('app/backup-temp')))->name('restore-'.uniqid())->force()->create();

        try {
            $this->components->task("Downloading {$archive} from [{$diskName}]", function () use ($disk, $path, $temporary): void {
                $this->download($disk, $path, $temporary->path('archive.zip'));
            });

            $dump = null;
            $this->components->task('Extracting the database dump', function () use ($temporary, &$dump): void {
                $dump = $this->extractDump($temporary->path('archive.zip'), $temporary->path('dump'));
            });

            if (! is_string($dump)) {
                throw new RuntimeException('No PostgreSQL dump in the archive.');
            }

            if ($intoCurrent) {
                $this->components->task("Dropping the schemas of [{$current}]", fn () => $this->resetSchemas($connection, $dump));
            } else {
                $this->components->task("Preparing database [{$target}]", fn () => $this->prepareDatabase($settings, $target, (bool) $this->option('drop')));
            }

            $this->components->task("Restoring into [{$target}] with psql", fn () => $this->restore($settings, $target, $dump));

            $tables = $this->countTables($settings, $target);
            $this->components->info("Database [{$target}] restored from {$archive}: {$tables} table(s) in schema public.");

            if ($intoCurrent) {
                $this->rotateSyncEpoch();
            }

            return self::SUCCESS;
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            $temporary->delete();
        }
    }

    /**
     * The database went back in time: the clients of the offline
     * synchronisation must drop their copy (packages/sync, sync:epoch). A
     * dump older than the journal has no sync tables: nothing to rotate.
     */
    protected function rotateSyncEpoch(): void
    {
        try {
            app(Epoch::class)->rotate();
            $this->components->info('Synchronisation epoch rotated: offline clients will resynchronise.');
        } catch (\Throwable) {
            $this->components->warn('The synchronisation epoch could not be rotated; run php artisan sync:epoch --rotate.');
        }
    }

    /**
     * Newest first.
     *
     * @return list<string>
     */
    protected function archives(Filesystem $disk): array
    {
        $files = array_filter($disk->files($this->backupDirectory()), static fn (string $file): bool => str_ends_with(strtolower($file), '.zip'));
        $names = array_map(static fn (string $file): string => basename($file), $files);
        rsort($names);

        return $names;
    }

    /**
     * @param  list<string>  $archives
     */
    protected function listArchives(string $diskName, array $archives): void
    {
        if ($archives === []) {
            $this->components->warn("No archive on disk [{$diskName}] in [{$this->backupDirectory()}].");

            return;
        }

        $disk = Storage::disk($diskName);
        $this->components->info("Archives on disk [{$diskName}] (newest first):");
        $this->table(['Archive', 'Size (MB)'], array_map(fn (string $archive): array => [
            $archive,
            number_format($disk->size($this->backupDirectory().'/'.$archive) / 1024 / 1024, 2),
        ], $archives));
    }

    protected function archivePath(Filesystem $disk, string $archive): ?string
    {
        $path = $this->backupDirectory().'/'.basename($archive);

        return $disk->exists($path) ? $path : null;
    }

    protected function download(Filesystem $disk, string $path, string $to): void
    {
        $stream = $disk->readStream($path);
        $local = fopen($to, 'wb');

        if ($stream === null || $local === false) {
            throw new RuntimeException("Cannot read [{$path}].");
        }

        stream_copy_to_stream($stream, $local);
        fclose($local);

        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    /**
     * The `db-dumps/postgresql-<database>.sql` entry of the archive
     * (spatie/laravel-backup layout), decompressed when the backup used the
     * gzip compressor, written to $directory. Returns the path of the dump.
     */
    protected function extractDump(string $archive, string $directory): string
    {
        $zip = new ZipArchive;

        if ($zip->open($archive) !== true) {
            throw new RuntimeException('Cannot open the archive (not a zip file?).');
        }

        $password = config('backup.backup.password');

        if (is_string($password) && $password !== '') {
            $zip->setPassword($password);
        }

        $entry = null;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            // The separator is "\" in an archive zipped on Windows.
            if (preg_match('#(^|[\\\\/])db-dumps[\\\\/]postgresql-.+\.sql(\.gz)?$#', $name) === 1) {
                $entry = $name;
                break;
            }
        }

        if ($entry === null) {
            $zip->close();

            throw new RuntimeException('No db-dumps/postgresql-*.sql entry in the archive (was the backup run with a PostgreSQL connection?).');
        }

        if (! is_dir($directory) && ! mkdir($directory, 0770, true)) {
            throw new RuntimeException("Cannot create [{$directory}].");
        }

        $target = $directory.'/'.(string) preg_replace('#^.*[\\\\/]#', '', $entry);
        $stream = $zip->getStream($entry);

        if ($stream === false) {
            $zip->close();

            throw new RuntimeException("Cannot read [{$entry}] from the archive (wrong BACKUP_ARCHIVE_PASSWORD?).");
        }

        $out = fopen($target, 'wb');

        if ($out === false) {
            throw new RuntimeException("Cannot write [{$target}].");
        }

        stream_copy_to_stream($stream, $out);
        fclose($out);
        fclose($stream);
        $zip->close();

        if (str_ends_with($target, '.gz')) {
            $plain = substr($target, 0, -3);
            $gz = gzopen($target, 'rb');
            $out = fopen($plain, 'wb');

            if ($gz === false || $out === false) {
                throw new RuntimeException("Cannot decompress [{$target}].");
            }

            while (! gzeof($gz)) {
                fwrite($out, (string) gzread($gz, 1 << 20));
            }

            gzclose($gz);
            fclose($out);
            unlink($target);
            $target = $plain;
        }

        return $target;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function prepareDatabase(array $settings, string $target, bool $drop): void
    {
        $maintenance = $this->maintenanceConnection($settings);
        $exists = $maintenance->selectOne('select 1 as present from pg_database where datname = ?', [$target]) !== null;

        if ($exists && $drop) {
            $maintenance->unprepared(sprintf('drop database %s with (force)', $this->identifier($target)));
            $exists = false;
        }

        if (! $exists) {
            $maintenance->unprepared(sprintf("create database %s template template0 encoding 'UTF8'", $this->identifier($target)));
        }

        DB::purge('backup-restore-maintenance');
    }

    /**
     * Into the current database (--force): drop public and every schema the
     * dump creates, so the plain SQL dump applies on a clean slate.
     */
    protected function resetSchemas(string $connection, string $dump): void
    {
        $schemas = ['public'];
        $handle = fopen($dump, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Cannot read [{$dump}].");
        }

        while (($line = fgets($handle)) !== false) {
            if (preg_match('/^CREATE SCHEMA (?:IF NOT EXISTS )?"?([A-Za-z_][A-Za-z0-9_]*)"?;/', $line, $matches) === 1) {
                $schemas[] = $matches[1];
            }
        }

        fclose($handle);
        $db = DB::connection($connection);

        foreach (array_unique($schemas) as $schema) {
            $db->unprepared(sprintf('drop schema if exists %s cascade', $this->identifier($schema)));
        }

        $db->unprepared('create schema public');
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function restore(array $settings, string $target, string $dump): void
    {
        $process = new Process([
            $this->binary($settings, 'psql'),
            '--host='.(string) ($settings['host'] ?? '127.0.0.1'),
            '--port='.(string) ($settings['port'] ?? '5432'),
            '--username='.(string) ($settings['username'] ?? ''),
            '--dbname='.$target,
            '--no-password',
            '--quiet',
            '--single-transaction',
            '-v', 'ON_ERROR_STOP=1',
            '--file='.$dump,
        ], null, [
            'PGPASSWORD' => (string) ($settings['password'] ?? ''),
        ], null, (float) ($settings['dump']['timeout'] ?? 3600));

        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('psql failed: '.trim($process->getErrorOutput() ?: $process->getOutput()));
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function countTables(array $settings, string $target): int
    {
        Config::set('database.connections.backup-restore-target', array_merge($settings, ['database' => $target]));
        DB::purge('backup-restore-target');

        try {
            $row = DB::connection('backup-restore-target')->selectOne("select count(*) as n from information_schema.tables where table_schema = 'public' and table_type = 'BASE TABLE'");

            return (int) ($row->n ?? 0);
        } finally {
            DB::purge('backup-restore-target');
        }
    }

    /**
     * A connection to the `postgres` maintenance database of the same
     * server, to create or drop the target.
     *
     * @param  array<string, mixed>  $settings
     */
    protected function maintenanceConnection(array $settings): ConnectionInterface
    {
        Config::set('database.connections.backup-restore-maintenance', array_merge($settings, ['database' => 'postgres', 'search_path' => 'public']));
        DB::purge('backup-restore-maintenance');

        return DB::connection('backup-restore-maintenance');
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function binary(array $settings, string $name): string
    {
        $directory = (string) ($settings['dump']['dump_binary_path'] ?? '');

        if ($directory === '') {
            return $name;
        }

        return rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$name;
    }

    protected function diskName(): string
    {
        $disk = $this->option('disk');

        if (is_string($disk) && $disk !== '') {
            return $disk;
        }

        $disks = (array) config('backup.backup.destination.disks', ['local']);

        return (string) ($disks[0] ?? 'local');
    }

    protected function backupDirectory(): string
    {
        return (string) config('backup.backup.name');
    }

    protected function identifier(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }
}
