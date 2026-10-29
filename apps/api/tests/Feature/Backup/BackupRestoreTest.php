<?php

declare(strict_types=1);

namespace Tests\Feature\Backup;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The restoration drill of docs/RESTAURATION.md: `backup:run` dumps the
 * test database with pg_dump, `backup:restore` rebuilds it with psql in a
 * throw-away database `<database>_restore`, which must hold the migrated
 * tables and a witness row committed before the backup.
 *
 * pg_dump / psql must have the major version of the server: the test looks
 * in DB_DUMP_BINARY_PATH, then the PATH, then the Laragon installs, and is
 * skipped when none matches.
 */
class BackupRestoreTest extends TestCase
{
    use RefreshDatabase;

    private const WITNESS_TABLE = 'backup_witness';

    private const WITNESS_CONNECTION = 'backup-witness';

    private const DISK = 'backup-tests';

    public function test_backups_are_scheduled_with_the_configured_times(): void
    {
        config(['backup.schedule.enabled' => true, 'backup.schedule.run_at' => '04:15', 'backup.schedule.clean_at' => '03:45']);

        $this->artisan('schedule:list')
            ->expectsOutputToContain('backup:run')
            ->expectsOutputToContain('backup:clean')
            ->expectsOutputToContain('webhooks:prune')
            ->assertSuccessful();
    }

    public function test_the_current_database_is_never_the_target_without_force(): void
    {
        Storage::fake(self::DISK);
        config(['backup.backup.destination.disks' => [self::DISK]]);
        Storage::disk(self::DISK)->put(config('backup.backup.name').'/2026-10-29-02-00-00.zip', 'not even a zip');

        $this->artisan('backup:restore', ['archive' => 'latest'])
            ->expectsOutputToContain('Refusing to restore into the current database')
            ->assertFailed();

        $this->artisan('backup:restore', ['archive' => 'latest', '--drop' => true, '--force' => true])
            ->expectsOutputToContain('--drop never applies to the current database')
            ->assertFailed();

        $this->artisan('backup:restore', ['archive' => 'latest', '--database' => 'bad name;'])
            ->expectsOutputToContain('Invalid database name')
            ->assertFailed();

        $this->artisan('backup:restore', ['archive' => 'missing.zip', '--database' => 'app_restore_missing'])
            ->expectsOutputToContain('not found')
            ->assertFailed();
    }

    public function test_a_backup_of_the_database_is_restored_into_a_throwaway_database(): void
    {
        $settings = (array) config('database.connections.pgsql');
        $binaries = $this->binaryDirectory();

        if ($binaries === null) {
            $this->markTestSkipped('No pg_dump / psql with the major version of the server (DB_DUMP_BINARY_PATH, PATH, Laragon).');
        }

        config([
            'database.connections.pgsql.dump.dump_binary_path' => $binaries,
            'backup.backup.destination.disks' => [self::DISK],
            'backup.backup.source.databases' => ['pgsql'],
            'backup.backup.password' => null,
            'backup.backup.database_dump_compressor' => null,
        ]);
        Storage::fake(self::DISK);

        $target = ((string) $settings['database']).'_restore';
        $this->witnessConnection($settings);

        try {
            // Committed outside the test transaction, so pg_dump sees it.
            DB::connection(self::WITNESS_CONNECTION)->statement('create table '.self::WITNESS_TABLE.' (id serial primary key, label text not null)');
            DB::connection(self::WITNESS_CONNECTION)->table(self::WITNESS_TABLE)->insert(['label' => 'restore me']);

            $this->artisan('backup:run', ['--only-db' => true, '--disable-notifications' => true])->assertSuccessful();

            $archives = array_filter(Storage::disk(self::DISK)->allFiles(), static fn (string $file): bool => str_ends_with($file, '.zip'));
            $this->assertCount(1, $archives, 'one archive on the backup disk');

            $this->artisan('backup:restore', ['archive' => 'latest', '--database' => $target, '--drop' => true])
                ->expectsOutputToContain("Database [{$target}] restored")
                ->assertSuccessful();

            Config::set('database.connections.backup-restored', array_merge($settings, ['database' => $target]));
            DB::purge('backup-restored');
            $restored = DB::connection('backup-restored');

            $tables = array_map(
                static fn (object $row): string => (string) $row->table_name,
                $restored->select("select table_name from information_schema.tables where table_schema = 'public' and table_type = 'BASE TABLE'"),
            );

            foreach (['migrations', 'users', 'realtime_outbox', 'webhooks', 'webhook_deliveries', self::WITNESS_TABLE] as $table) {
                $this->assertContains($table, $tables, "table {$table} restored");
            }

            $this->assertSame('restore me', $restored->table(self::WITNESS_TABLE)->value('label'));
            $this->assertSame(
                (int) DB::connection(self::WITNESS_CONNECTION)->table('migrations')->count(),
                (int) $restored->table('migrations')->count(),
                'every migration row restored',
            );

            // Restoring again into the same name needs --drop.
            $this->artisan('backup:restore', ['archive' => 'latest', '--database' => $target, '--drop' => true])->assertSuccessful();
        } finally {
            DB::purge('backup-restored');
            DB::connection(self::WITNESS_CONNECTION)->statement('drop table if exists '.self::WITNESS_TABLE);
            DB::purge(self::WITNESS_CONNECTION);
            $this->dropDatabase($settings, $target);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function witnessConnection(array $settings): void
    {
        Config::set('database.connections.'.self::WITNESS_CONNECTION, $settings);
        DB::purge(self::WITNESS_CONNECTION);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function dropDatabase(array $settings, string $database): void
    {
        Config::set('database.connections.backup-maintenance', array_merge($settings, ['database' => 'postgres']));
        DB::purge('backup-maintenance');
        DB::connection('backup-maintenance')->unprepared(sprintf('drop database if exists "%s" with (force)', $database));
        DB::purge('backup-maintenance');
    }

    /**
     * The directory ('' = PATH) of a pg_dump whose major version is the
     * server's, or null.
     */
    private function binaryDirectory(): ?string
    {
        $server = (int) floor(((int) DB::selectOne('show server_version_num')->server_version_num) / 10000);
        $candidates = [];

        $env = (string) env('DB_DUMP_BINARY_PATH', '');

        if ($env !== '') {
            $candidates[] = $env;
        }

        $candidates[] = '';

        if (PHP_OS_FAMILY === 'Windows') {
            foreach (glob('C:/laragon/bin/postgresql/*/bin') ?: [] as $directory) {
                $candidates[] = $directory;
            }
        }

        foreach ($candidates as $directory) {
            $binary = $directory === '' ? 'pg_dump' : rtrim($directory, '/\\').DIRECTORY_SEPARATOR.'pg_dump';
            $process = new Process([$binary, '--version']);

            try {
                $process->run();
            } catch (\Throwable) {
                continue;
            }

            if ($process->isSuccessful() && preg_match('/\b(\d+)\.\d+/', $process->getOutput(), $matches) === 1 && (int) $matches[1] === $server) {
                return $directory;
            }
        }

        return null;
    }
}
