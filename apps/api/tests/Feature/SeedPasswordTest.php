<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The production admin account never ships with a default password, a missing
 * configuration stops the seeding before anything is written, and re-seeding
 * never resets a password changed since.
 */
class SeedPasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->app['env'] = 'testing';

        parent::tearDown();
    }

    /**
     * Runs a seeder without `db:seed`, which asks for confirmation in production.
     *
     * @param  class-string<Seeder>  $class
     */
    private function runSeeder(string $class): void
    {
        $this->app->make($class)->setContainer($this->app)->__invoke();
    }

    public function test_production_refuses_to_seed_anything_without_admin_credentials(): void
    {
        config(['services.admin.email' => null, 'services.admin.password' => null]);
        $this->app['env'] = 'production';

        try {
            $this->runSeeder(DatabaseSeeder::class);
            $this->fail('The production seeding must refuse to run without ADMIN_PASSWORD.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ADMIN_PASSWORD', $e->getMessage());
        }

        $this->assertSame(0, Role::count(), 'no seeder may run before the credentials check');
    }

    public function test_an_invalid_admin_email_is_refused(): void
    {
        config(['services.admin.email' => 'not-an-email', 'services.admin.password' => 'Strong-Pass-1!']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ADMIN_EMAIL');

        UserSeeder::assertAdminCredentialsConfigured();
    }

    public function test_reseeding_keeps_a_password_changed_since(): void
    {
        Role::findOrCreate('user', 'api');
        Role::findOrCreate('admin', 'api');
        foreach (['browse_admin_create', 'browse_admin_read', 'browse_admin_update', 'browse_admin_delete'] as $permission) {
            Permission::findOrCreate($permission, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        config(['services.admin.email' => 'owner@example.test', 'services.admin.password' => 'Initial-Admin-1!']);
        $this->app['env'] = 'production';

        $this->runSeeder(UserSeeder::class);

        $admin = User::where('email', 'owner@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('Initial-Admin-1!', $admin->password));
        $this->assertTrue($admin->hasRole('admin'));
        $this->assertTrue($admin->hasVerifiedEmail());

        $admin->forceFill(['password' => Hash::make('Changed-By-User-2!')])->save();

        $this->runSeeder(UserSeeder::class);

        $this->assertTrue(Hash::check('Changed-By-User-2!', $admin->fresh()->password));
        $this->assertSame(1, User::where('email', 'owner@example.test')->count());
    }
}
