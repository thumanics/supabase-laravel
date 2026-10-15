<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class Init extends Command
{
    protected $signature = 'app:init {--force : Force operation to run}';

    protected $description = 'Initialize application (Cache, Logo, Migrations, Seeds, Storage)';

    public function handle()
    {
        $this->info('🚀 Starting App Initialization...');

        // 0. NETTOYAGE DU CACHE (PRIORITÉ ABSOLUE)
        $this->handleCache();

        // 1. Wait for Database
        $this->waitForDb();

        // 3. Storage Link
        $this->handleStorageLink();

        // 4. Migrations
        $this->handleMigrations();

        // 5. Seeders
        $this->handleSeeders();

        // 6. Warm production caches (config, routes, events, views). Without
        //    this step every HTTP request pays the cost of re-parsing config
        //    files + re-compiling route definitions. `optimize` only runs if
        //    APP_DEBUG=false — the framework's own safety net against caching
        //    debug state into production.
        $this->warmCaches();

        $this->info('✅ App Initialization Complete!');

        return 0;
    }

    private function warmCaches(): void
    {
        if (config('app.debug')) {
            $this->comment('✓ APP_DEBUG=true — skipping cache warm (dev mode).');

            return;
        }

        $this->info('🔥 Warming production caches (optimize)...');
        try {
            $this->call('optimize');
            $this->info('✅ Caches warmed (config, routes, events, views).');
        } catch (\Exception $e) {
            $this->warn('⚠️ Could not warm caches: '.$e->getMessage());
        }
    }

    private function handleCache(): void
    {
        $this->info('🧹 Clearing application cache...');
        try {
            $this->call('optimize:clear');
            $this->call('view:clear');
            $this->info('✅ Cache cleared (Config, Routes, Views, Events).');
        } catch (\Exception $e) {
            $this->warn('⚠️ Could not clear cache: '.$e->getMessage());
        }
    }

    private function waitForDb(): void
    {
        $this->info('Checking Database connection...');
        $maxRetries = 30;
        $attempt = 0;

        while ($attempt < $maxRetries) {
            try {
                DB::purge();
                DB::connection()->getPdo();
                $this->info('✅ Database connected.');

                return;
            } catch (\Exception $e) {
                $this->warn('Waiting for Database... ('.($attempt + 1)."/$maxRetries)");
                sleep(1);
                $attempt++;
            }
        }
        $this->error('❌ Database connection failed.');
    }

    private function handleStorageLink(): void
    {
        if (File::exists(public_path('storage'))) {
            $this->comment('✓ Storage link already exists.');

            return;
        }

        $this->call('storage:link');
        $this->info('✅ Storage link created.');
    }

    private function handleMigrations(): void
    {
        try {
            $this->info('📊 Running Migrations...');
            $this->call('migrate', ['--force' => true]);
            $this->info('✅ Migrations completed.');
        } catch (\Exception $e) {
            $this->error('❌ Migration error: '.$e->getMessage());
        }
    }

    private function handleSeeders(): void
    {
        $flagFile = storage_path('app/.seeded');

        // The flag lives on the storage volume, the data in the database: a
        // database reset with the volume kept left the flag in place and the
        // platform without any account. An empty roles table means "not seeded"
        // whatever the flag says.
        $databaseSeeded = $this->databaseLooksSeeded();

        if (File::exists($flagFile) && $databaseSeeded && ! $this->option('force')) {
            $this->comment('✓ Seeders already ran.');

            return;
        }

        if (File::exists($flagFile) && ! $databaseSeeded) {
            $this->warn('⚠️ Seed flag present but the database has no roles: seeding again.');
        }

        $this->info('🌱 Running Seeders...');
        try {
            $exitCode = $this->call('db:seed', ['--force' => true]);
        } catch (\Throwable $e) {
            // \Throwable, not \Exception: a missing class (e.g. Faker in
            // production) is an \Error and used to escape this handler.
            $this->error('❌ Seeding failed: '.$e->getMessage());

            return;
        }

        if ($exitCode !== 0) {
            // No flag: the next start retries instead of skipping for good.
            $this->error("❌ Seeding failed (exit code {$exitCode}); it will run again at the next start.");

            return;
        }

        File::put($flagFile, date('Y-m-d H:i:s'));
        $this->info('✅ Seeders completed.');
    }

    private function databaseLooksSeeded(): bool
    {
        try {
            return DB::table(config('permission.table_names.roles', 'roles'))->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
