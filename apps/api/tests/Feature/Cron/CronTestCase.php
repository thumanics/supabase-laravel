<?php

declare(strict_types=1);

namespace Tests\Feature\Cron;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Cron\Models\CronJob;
use Tests\TestCase;

/**
 * Shared fixtures of the packages/cron tests: an administrator, a member,
 * and a scheduled job row written as the connection role.
 */
abstract class CronTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $member;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('user', 'api');
        Role::findOrCreate('admin', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->admin = $this->makeUser('admin');
        $this->member = $this->makeUser('user');
    }

    protected function makeUser(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_blocked' => false, 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    protected function actAs(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function cronJob(array $attributes = []): CronJob
    {
        $job = new CronJob;
        $job->forceFill(array_merge([
            'name' => 'prune-runs',
            'schedule' => '0 3 * * *',
            'timezone' => 'UTC',
            'type' => CronJob::TYPE_COMMAND,
            'target' => 'cron:prune',
            'arguments' => ['--days' => 7],
            'active' => true,
        ], $attributes))->save();

        return $job;
    }
}
