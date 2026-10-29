<?php

declare(strict_types=1);

namespace Tests\Feature\Rls;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Cron\Models\CronJob;
use SupabaseLaravel\Cron\Models\CronJobRun;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\RlsManager;
use Tests\TestCase;

/**
 * Policies of the packages/cron tables (migration add_rls_policies_to_cron_tables):
 * cron_jobs and cron_job_runs belong to the administrators only, proven at
 * the database level (raw SQL under `SET LOCAL ROLE authenticated` + claims,
 * Eloquent under Rls::asUser()), while the connection role (scheduler, worker)
 * keeps every row.
 */
class CronTablePoliciesTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = ['cron_jobs', 'cron_job_runs'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_rls_is_enabled_with_an_admin_and_a_service_policy_on_each_table(): void
    {
        $tables = collect(DB::select(<<<'SQL'
            select relname, relrowsecurity, relforcerowsecurity
            from pg_class
            where relnamespace = 'public'::regnamespace and relkind = 'r'
            SQL))->keyBy('relname');

        $policies = collect(DB::select("select tablename, policyname, cmd, roles from pg_policies where schemaname = 'public'"));
        $service = (string) config('rls.roles.service', 'service_role');

        foreach (self::TABLES as $table) {
            $this->assertTrue($tables[$table]->relrowsecurity, "RLS must be enabled on {$table}");
            $this->assertFalse($tables[$table]->relforcerowsecurity, "RLS is not forced on {$table}: the scheduler and the worker keep every row");

            $own = $policies->where('tablename', $table)->keyBy('policyname');
            $this->assertSame(["{$table}_admin", "{$table}_service_role"], $own->keys()->sort()->values()->all());
            $this->assertSame('ALL', $own["{$table}_admin"]->cmd);
            $this->assertSame('{authenticated}', $own["{$table}_admin"]->roles);
            $this->assertSame('ALL', $own["{$table}_service_role"]->cmd);
            $this->assertSame('{'.$service.'}', $own["{$table}_service_role"]->roles);
        }

        // anon has no grant at all on these tables (deny by default).
        foreach (self::TABLES as $table) {
            $grants = DB::select('select privilege_type from information_schema.role_table_grants where table_name = ? and grantee = ?', [$table, (string) config('rls.roles.anon', 'anon')]);
            $this->assertSame([], $grants, "{$table}: nothing is granted to anon");
        }
    }

    public function test_an_administrator_sees_and_writes_the_jobs_a_member_sees_nothing(): void
    {
        $admin = $this->makeUser('admin');
        $member = $this->makeUser('user');
        $job = $this->cronJob();
        $run = $job->runs()->create(['status' => CronJobRun::STATUS_SUCCEEDED, 'started_at' => now(), 'finished_at' => now()]);

        $this->assertSame([$job->id], $this->directSql($admin, 'select id from cron_jobs'));
        $this->assertSame([$run->id], $this->directSql($admin, 'select id from cron_job_runs'));
        $this->assertSame([], $this->directSql($member, 'select id from cron_jobs'));
        $this->assertSame([], $this->directSql($member, 'select id from cron_job_runs'));

        $this->assertSame(1, Rls::asUser($admin, fn (): int => CronJob::query()->count()));
        $this->assertSame(0, Rls::asUser($member, fn (): int => CronJob::query()->count()));
        $this->assertSame(0, Rls::asUser($member, fn (): int => CronJobRun::query()->count()));

        // A member can neither insert, update nor delete; an administrator can.
        $this->assertNotNull($this->directSqlFailure($member, "insert into cron_jobs (name, schedule, type, target, active, created_at, updated_at) values ('member-job', '* * * * *', 'command', 'cron:prune', true, now(), now())"));
        $this->assertNull($this->directSqlFailure($member, "update cron_jobs set active = false where id = {$job->id}"));
        $this->assertTrue($job->refresh()->active, 'the update of a member touches no row');
        $this->assertNull($this->directSqlFailure($member, "delete from cron_jobs where id = {$job->id}"));
        $this->assertSame(1, CronJob::query()->count());

        $this->assertNull($this->directSqlFailure($admin, "insert into cron_jobs (name, schedule, type, target, active, created_at, updated_at) values ('admin-job', '* * * * *', 'command', 'cron:prune', true, now(), now())"));
        $this->assertSame(2, CronJob::query()->count());
        $this->assertNull($this->directSqlFailure($admin, "delete from cron_jobs where name = 'admin-job'"));
        $this->assertSame(1, CronJob::query()->count());

        // Outside any RLS context (the scheduler, the worker): every row.
        $this->assertNull(Rls::role());
        $this->assertSame(1, CronJob::query()->count());
        $this->assertSame(1, CronJobRun::query()->count());
    }

    public function test_the_service_role_sees_everything(): void
    {
        $this->cronJob();

        $this->assertSame(1, Rls::asService(fn (): int => CronJob::query()->count()));
    }

    /**
     * @return list<mixed>
     */
    private function directSql(User $user, string $sql): array
    {
        $claims = $this->claims($user);

        return DB::transaction(function () use ($claims, $sql): array {
            DB::unprepared('set local role authenticated');
            DB::select('select set_config(?, ?, true)', [RlsManager::CLAIMS_SETTING, $claims]);

            try {
                return array_map(fn (object $row) => array_values((array) $row)[0], DB::select($sql));
            } finally {
                DB::unprepared('reset role');
            }
        });
    }

    private function directSqlFailure(User $user, string $sql): ?QueryException
    {
        $claims = $this->claims($user);

        try {
            DB::transaction(function () use ($claims, $sql): void {
                DB::unprepared('set local role authenticated');
                DB::select('select set_config(?, ?, true)', [RlsManager::CLAIMS_SETTING, $claims]);
                DB::statement($sql);
                DB::unprepared('reset role');
            });
        } catch (QueryException $exception) {
            return $exception;
        }

        return null;
    }

    private function claims(User $user): string
    {
        return json_encode([
            'sub' => (string) $user->id,
            'role' => 'authenticated',
            'app_metadata' => ['roles' => $user->getRoleNames()->values()->all()],
        ], JSON_THROW_ON_ERROR);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_blocked' => false, 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function cronJob(): CronJob
    {
        $job = new CronJob;
        $job->forceFill([
            'name' => 'prune-runs',
            'schedule' => '0 3 * * *',
            'type' => CronJob::TYPE_COMMAND,
            'target' => 'cron:prune',
            'active' => true,
        ])->save();

        return $job;
    }
}
