<?php

declare(strict_types=1);

namespace Tests\Feature\Rls;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\RlsManager;
use Tests\TestCase;

/**
 * Policies of the tables served by /rest/v1 (migration
 * add_rls_policies_to_rest_tables), proven at the database level: raw SQL
 * under `SET LOCAL ROLE authenticated` + claims, Eloquent through
 * Rls::asUser(), and the service role / classic /api routes that must keep
 * seeing everything.
 */
class RestTablePoliciesTest extends TestCase
{
    use RefreshDatabase;

    private const REST_TABLES = ['users', 'categories', 'countries', 'menus', 'modules', 'roles', 'permissions'];

    private const REFERENCE_TABLES = ['categories', 'countries', 'menus', 'modules', 'roles', 'permissions'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_rls_is_enabled_with_the_expected_policies_on_every_rest_table(): void
    {
        $tables = collect(DB::select(<<<'SQL'
            select relname, relrowsecurity, relforcerowsecurity
            from pg_class
            where relnamespace = 'public'::regnamespace and relkind = 'r'
            SQL))->keyBy('relname');

        foreach (self::REST_TABLES as $table) {
            $this->assertTrue($tables[$table]->relrowsecurity, "RLS must be enabled on {$table}");
            $this->assertFalse($tables[$table]->relforcerowsecurity, "RLS is not forced on {$table}: the owner (classic API) keeps every row");
        }

        $policies = collect(DB::select("select tablename, policyname, cmd, roles from pg_policies where schemaname = 'public'"));

        foreach (self::REFERENCE_TABLES as $table) {
            $this->assertSame(
                ['DELETE' => "{$table}_delete_admin", 'INSERT' => "{$table}_insert_admin", 'SELECT' => "{$table}_select_authenticated", 'UPDATE' => "{$table}_update_admin"],
                $policies->where('tablename', $table)->sortBy('cmd')->pluck('policyname', 'cmd')->all(),
            );
        }

        $this->assertSame(
            ['DELETE' => 'users_delete_admin_not_self', 'INSERT' => 'users_insert_admin', 'SELECT' => 'users_select_self_or_admin', 'UPDATE' => 'users_update_self_or_admin'],
            $policies->where('tablename', 'users')->sortBy('cmd')->pluck('policyname', 'cmd')->all(),
        );

        // Every policy targets the authenticated role only: anon has none (deny by default).
        $policies->whereIn('tablename', self::REST_TABLES)->each(
            fn ($policy) => $this->assertSame('{authenticated}', $policy->roles, $policy->policyname),
        );
    }

    public function test_a_member_reads_only_their_own_users_row_in_direct_sql(): void
    {
        $member = $this->makeUser('user');
        $other = $this->makeUser('user');
        $admin = $this->makeUser('admin');

        // Raw SQL, no package helper: BEGIN, SET LOCAL ROLE, claims, SELECT.
        $this->assertSame([$member->id], $this->directSql($member, 'select id from users order by id'));
        $this->assertSame([], $this->directSql($member, "select id from users where id = {$other->id}"));
        $this->assertSame([], $this->directSql($member, "select id from users where email = '{$other->email}'"));
        $this->assertSame([1], $this->directSql($member, 'select count(*)::int from users'));

        // Same through Eloquent under Rls::asUser().
        $this->assertSame([$member->id], Rls::asUser($member, fn () => User::query()->pluck('id')->all()));
        $this->assertNull(Rls::asUser($member, fn () => User::query()->find($other->id)));
        $this->assertSame(0, Rls::asUser($member, fn () => User::query()->whereKey($other->id)->count()));

        // An administrator lists everybody.
        $this->assertSame([$member->id, $other->id, $admin->id], $this->directSql($admin, 'select id from users order by id'));
    }

    public function test_a_member_cannot_write_another_users_row_but_can_update_their_own(): void
    {
        $member = $this->makeUser('user');
        $other = $this->makeUser('user');

        $this->assertSame(0, Rls::asUser($member, fn () => DB::table('users')->where('id', $other->id)->update(['first_name' => 'Forged'])));
        $this->assertSame(0, Rls::asUser($member, fn () => DB::table('users')->where('id', $other->id)->delete()));
        $this->assertSame(0, Rls::asUser($member, fn () => DB::table('users')->delete()), 'a member deletes nobody, not even themselves');

        $this->assertSame(1, Rls::asUser($member, fn () => DB::table('users')->where('id', $member->id)->update(['first_name' => 'Mine'])));

        try {
            Rls::asUser($member, fn () => DB::table('users')->insert($this->userRow('forged@example.test')));
            $this->fail('WITH CHECK violation expected');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('row-level security policy', $exception->getMessage());
        }

        $this->assertSame('Mine', User::query()->find($member->id)?->first_name);
        $this->assertSame($other->first_name, User::query()->find($other->id)?->first_name);
        $this->assertSame(0, User::query()->where('email', 'forged@example.test')->count());
    }

    public function test_an_administrator_writes_every_users_row_except_deleting_themselves(): void
    {
        $admin = $this->makeUser('admin');
        $member = $this->makeUser('user');

        $this->assertSame(1, Rls::asUser($admin, fn () => DB::table('users')->where('id', $member->id)->update(['first_name' => 'Renamed'])));
        $this->assertTrue(Rls::asUser($admin, fn () => DB::table('users')->insert($this->userRow('new@example.test'))));
        $this->assertSame(0, Rls::asUser($admin, fn () => DB::table('users')->where('id', $admin->id)->delete()), 'UserPolicy::delete refuses self');
        $this->assertSame(1, Rls::asUser($admin, fn () => DB::table('users')->where('id', $member->id)->delete()));

        $this->assertNotNull(User::query()->find($admin->id));
        $this->assertNull(User::query()->find($member->id));
        $this->assertSame(1, User::query()->where('email', 'new@example.test')->count());
    }

    public function test_reference_tables_are_readable_by_any_account_and_written_by_administrators_only(): void
    {
        $this->seedReferenceRows();
        $member = $this->makeUser('user');
        $admin = $this->makeUser('admin');

        foreach (self::REFERENCE_TABLES as $table) {
            $total = DB::table($table)->count();
            $this->assertGreaterThan(0, $total, "fixture rows expected in {$table}");

            $this->assertSame([$total], $this->directSql($member, "select count(*)::int from {$table}"), "{$table}: a member reads every row");
            $this->assertSame([$total], $this->directSql($admin, "select count(*)::int from {$table}"));

            $this->assertSame(0, Rls::asUser($member, fn () => DB::table($table)->update(['updated_at' => now()])), "{$table}: a member updates nothing");
            $this->assertSame(0, Rls::asUser($member, fn () => DB::table($table)->delete()), "{$table}: a member deletes nothing");
            $this->assertSame($total, Rls::asUser($admin, fn () => DB::table($table)->update(['updated_at' => now()])), "{$table}: an administrator updates every row");
            $this->assertSame($total, DB::table($table)->count(), "{$table}: nothing was lost");
        }

        try {
            Rls::asUser($member, fn () => DB::table('categories')->insert(['name' => 'Forged', 'slug' => 'forged']));
            $this->fail('WITH CHECK violation expected');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('row-level security policy', $exception->getMessage());
        }

        $this->assertTrue(Rls::asUser($admin, fn () => DB::table('categories')->insert(['name' => 'Fresh', 'slug' => 'fresh'])));
        $this->assertSame(1, Rls::asUser($admin, fn () => DB::table('categories')->where('slug', 'fresh')->delete()));
        $this->assertSame(0, DB::table('categories')->where('slug', 'forged')->count());
    }

    public function test_the_anonymous_role_reads_no_row_of_any_rest_table(): void
    {
        $this->seedReferenceRows();
        $this->makeUser('user');

        foreach (self::REST_TABLES as $table) {
            $this->assertSame(0, Rls::asAnonymous(fn () => DB::table($table)->count()), "{$table}: anon has no policy");
        }
    }

    public function test_the_service_role_and_the_classic_api_keep_seeing_every_row(): void
    {
        $admin = $this->makeUser('admin');
        $member = $this->makeUser('user');
        $this->seedReferenceRows();

        $this->assertSame([$admin->id, $member->id], Rls::asService(fn () => User::query()->orderBy('id')->pluck('id')->all()));
        $this->assertSame(1, Rls::asService(fn () => DB::table('users')->where('id', $member->id)->update(['first_name' => 'Service'])));

        // Outside any RLS context (jobs, commands, /api): the connection role owns the tables.
        $this->assertFalse(Rls::active());
        $this->assertSame(2, User::query()->count());

        // The classic /api routes do not carry the rls middleware: the admin directory lists everybody.
        Sanctum::actingAs($admin, ['*'], 'sanctum');
        $this->getJson('/api/users')
            ->assertOk()
            ->assertJsonCount(2, 'data');
        $this->getJson('/api/categories')->assertOk();

        // The middleware stays on /rest/v1: a member only gets their own row there.
        Sanctum::actingAs($member, ['*'], 'sanctum');
        $this->getJson("/rest/v1/users?select=id&id=in.({$admin->id},{$member->id})")
            ->assertOk()
            ->assertExactJson([['id' => $member->id]]);
    }

    public function test_the_migration_is_reversible(): void
    {
        $this->artisan('migrate:rollback', ['--step' => 1, '--no-interaction' => true])->assertSuccessful();

        $this->assertSame(0, DB::table('pg_policies')->where('schemaname', 'public')->whereIn('tablename', self::REST_TABLES)->count());
        foreach (self::REST_TABLES as $table) {
            $this->assertFalse(DB::selectOne("select relrowsecurity from pg_class where oid = '{$table}'::regclass")->relrowsecurity);
        }

        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
        $this->assertSame(28, DB::table('pg_policies')->where('schemaname', 'public')->whereIn('tablename', self::REST_TABLES)->count());
    }

    /**
     * Runs one statement the way an external SQL client would, without the
     * package helpers: BEGIN, SET LOCAL ROLE authenticated, the claims GUC.
     *
     * @return list<mixed> first column of every row
     */
    private function directSql(User $user, string $sql): array
    {
        $claims = json_encode([
            'sub' => (string) $user->id,
            'role' => 'authenticated',
            'app_metadata' => ['roles' => $user->getRoleNames()->values()->all()],
        ], JSON_THROW_ON_ERROR);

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

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_blocked' => false, 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function userRow(string $email): array
    {
        return ['first_name' => 'New', 'last_name' => 'Account', 'email' => $email, 'slug' => str_replace(['@', '.'], '-', $email), 'created_at' => now(), 'updated_at' => now()];
    }

    private function seedReferenceRows(): void
    {
        $now = now();
        $categoryId = DB::table('categories')->insertGetId(['name' => 'Reference', 'slug' => 'reference', 'order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('countries')->insert(['country_code' => 'CI', 'country_name' => 'Ivory Coast', 'image_url' => 'ci.png', 'dial_code' => '+225', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('menus')->insert(['name' => 'Home', 'icon' => 'home', 'color' => '#000', 'route' => '/home', 'roles' => '[]', 'slug' => 'home', 'category_id' => $categoryId, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('modules')->insert(['slug' => 'invoices', 'label' => 'Invoices', 'label_singular' => 'Invoice', 'fields' => '[]', 'actions' => '[]', 'roles' => '[]', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('permissions')->insert(['name' => 'invoices.read', 'guard_name' => 'api', 'created_at' => $now, 'updated_at' => $now]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
