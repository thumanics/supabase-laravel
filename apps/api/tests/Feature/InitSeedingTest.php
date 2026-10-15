<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * app:init seeds at container start. The seed flag sits on the storage volume
 * while the data sits in the database, so the decision must follow the
 * database, and a failed seeding must never leave the flag behind.
 */
class InitSeedingTest extends TestCase
{
    private string $storage;

    private string $database;

    protected function setUp(): void
    {
        parent::setUp();

        // Never touch the real storage/app/.seeded of the checkout.
        $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'app-init-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/app');
        $this->app->useStoragePath($this->storage);

        // A file database, not :memory: — app:init calls DB::purge() while
        // waiting for the database, which would hand it a fresh empty
        // in-memory database.
        $this->database = $this->storage.DIRECTORY_SEPARATOR.'init.sqlite';
        touch($this->database);
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->database,
            'telescope.storage.database.connection' => 'sqlite',
        ]);
        DB::purge('sqlite');
        $this->artisan('migrate', ['--force' => true]);

        $this->app['env'] = 'production';
        config([
            'services.admin.email' => 'owner@example.test',
            'services.admin.password' => 'Seed-Admin-Pass-1',
        ]);
    }

    protected function tearDown(): void
    {
        $this->app['env'] = 'testing';
        DB::disconnect('sqlite');
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    private function flag(): string
    {
        return $this->storage.'/app/.seeded';
    }

    public function test_reset_database_is_seeded_again_even_if_the_flag_exists(): void
    {
        File::put($this->flag(), '2026-10-14 02:43:00');
        $this->assertSame(0, Role::count());

        $this->artisan('app:init')->assertSuccessful();

        $this->assertTrue(User::where('email', 'owner@example.test')->exists());
        $this->assertTrue(Role::where('name', 'admin')->exists());
    }

    public function test_seeded_database_with_flag_is_not_seeded_again(): void
    {
        Role::findOrCreate('admin', 'api');
        File::put($this->flag(), '2026-10-14 02:43:00');

        $this->artisan('app:init')->assertSuccessful();

        $this->assertFalse(User::where('email', 'owner@example.test')->exists());
    }

    public function test_failed_seeding_does_not_write_the_flag(): void
    {
        // Production refuses to seed without the admin password.
        config(['services.admin.password' => '']);

        $this->artisan('app:init')->assertSuccessful();

        $this->assertFileDoesNotExist($this->flag());
        $this->assertSame(0, User::count());
    }
}
