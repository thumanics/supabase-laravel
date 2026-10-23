<?php

namespace Tests\Feature\Rls;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;
use Tests\TestCase;

/**
 * Blueprint macros and Rls::* helpers used from migrations.
 */
class RlsMigrationHelpersTest extends TestCase
{
    use RefreshDatabase;

    public function test_blueprint_macros_enable_rls_grant_and_create_policies(): void
    {
        Schema::create('rls_widgets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->enableRowLevelSecurity(force: true);
            $table->grantTo('authenticated', ['select', 'insert']);
            $table->grantTo('anon', ['select']);
            $table->policy('widgets_read')->for('select')->to(['authenticated', 'anon'])->using('true');
            $table->policy()->for('insert')->to('authenticated')->withCheck('(select auth.uid()) = owner_id');
            $table->policy('widgets_mfa')->restrictive()->for('select')->to('authenticated')->using("auth.aal() = 'aal2'");
        });

        $table = DB::selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'rls_widgets'");
        $this->assertTrue($table->relrowsecurity);
        $this->assertTrue($table->relforcerowsecurity);

        $policies = collect(DB::select("select policyname, permissive, cmd, roles from pg_policies where tablename = 'rls_widgets'"))->keyBy('policyname');
        $this->assertSame(['rls_widgets_insert_authenticated', 'widgets_mfa', 'widgets_read'], $policies->keys()->sort()->values()->all());
        $this->assertSame('SELECT', $policies['widgets_read']->cmd);
        $this->assertSame('PERMISSIVE', $policies['widgets_read']->permissive);
        $this->assertSame('RESTRICTIVE', $policies['widgets_mfa']->permissive);
        $this->assertSame('INSERT', $policies['rls_widgets_insert_authenticated']->cmd);

        $this->assertTrue(DB::selectOne("select has_table_privilege('authenticated', 'rls_widgets', 'insert') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'rls_widgets', 'delete') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('anon', 'rls_widgets', 'insert') as ok")->ok);

        Schema::table('rls_widgets', function (Blueprint $table) {
            $table->dropPolicy('widgets_mfa');
            $table->revokeFrom('anon');
            $table->disableRowLevelSecurity();
        });

        $this->assertCount(2, DB::select("select 1 from pg_policies where tablename = 'rls_widgets'"));
        $this->assertFalse(DB::selectOne("select relrowsecurity from pg_class where relname = 'rls_widgets'")->relrowsecurity);
        $this->assertFalse(DB::selectOne("select has_table_privilege('anon', 'rls_widgets', 'select') as ok")->ok);
    }

    public function test_static_helpers_do_the_same_after_the_table_exists(): void
    {
        Schema::create('rls_things', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
        });

        Rls::enable('rls_things');
        Rls::expose('rls_things');
        Rls::policy('rls_things')->for('select')->to('authenticated')->using('user_id = auth.uid()')->create();
        Rls::policy('rls_things', 'things_write')->for('update')->to('authenticated')->using('user_id = auth.uid()')->withCheck('user_id = auth.uid()')->create();

        $policies = collect(DB::select("select policyname from pg_policies where tablename = 'rls_things'"))->pluck('policyname')->sort()->values()->all();
        $this->assertSame(['rls_things_select_authenticated', 'things_write'], $policies);

        Rls::policy('rls_things', 'things_write')->for('update')->to('authenticated')->using('false')->recreate();
        Rls::dropPolicy('rls_things', 'rls_things_select_authenticated');
        $this->assertSame(['things_write'], collect(DB::select("select policyname from pg_policies where tablename = 'rls_things'"))->pluck('policyname')->all());

        Rls::revoke('rls_things');
        Rls::disable('rls_things');
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'rls_things', 'select') as ok")->ok);
    }

    /**
     * The guard of the policy migrations: the connection role keeps every row
     * of the tables it enables RLS on (owner or member of the owner, superuser,
     * BYPASSRLS), or the migration refuses to run.
     */
    public function test_the_connection_role_guard_accepts_owners_and_refuses_bystanders(): void
    {
        if (! DB::selectOne('select rolsuper from pg_roles where rolname = current_user')->rolsuper) {
            $this->markTestSkipped('needs a superuser connection to impersonate other roles');
        }

        Schema::create('rls_things', function (Blueprint $table) {
            $table->id();
        });

        // CREATE ROLE is transactional: both roles vanish with the test transaction.
        DB::unprepared('create role rls_test_owner nologin');
        DB::unprepared('create role rls_test_heir nologin in role rls_test_owner');
        DB::unprepared('create role rls_test_bystander nologin');
        DB::unprepared('alter table rls_things owner to rls_test_owner');

        // The superuser running the tests passes whoever owns the table.
        Rls::assertConnectionRoleKeepsEveryRow(['rls_things'], 'the classic /api routes');

        try {
            foreach (['rls_test_owner', 'rls_test_heir'] as $role) {
                DB::unprepared("set local role {$role}");
                Rls::assertConnectionRoleKeepsEveryRow(['rls_things'], 'the classic /api routes');
                DB::unprepared('reset role');
            }

            DB::unprepared('set local role rls_test_bystander');
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('rls: table "rls_things" is owned by role "rls_test_owner", not by the connection role "rls_test_bystander" (neither superuser nor BYPASSRLS).'
                .' Once row level security is enabled, the classic /api routes (which run as "rls_test_bystander" outside any RLS context) would see no row.'
                .' Either `alter table "rls_things" owner to "rls_test_bystander"` or, as a superuser, `alter role "rls_test_bystander" bypassrls`, then run the migration again.');
            Rls::assertConnectionRoleKeepsEveryRow(['rls_things'], 'the classic /api routes');
        } finally {
            DB::unprepared('reset role');
        }
    }

    public function test_the_connection_role_guard_ignores_tables_that_do_not_exist_yet(): void
    {
        // Same as the policy migrations on a fresh database: nothing to protect, nothing to refuse.
        Rls::assertConnectionRoleKeepsEveryRow(['users', 'rls_missing_table'], 'the classic /api routes');
        $this->assertTrue(true);
    }

    public function test_policy_builder_generates_postgres_ddl_and_validates_input(): void
    {
        $sql = (new PolicyBuilder('notes'))->for('update')->to(['authenticated', 'public'])
            ->using('(select auth.uid()) = user_id')->withCheck('(select auth.uid()) = user_id')->toSql('pre_');

        $this->assertSame(
            'create policy "notes_update_authenticated_public" on "pre_notes" as permissive for update to "authenticated", public using ((select auth.uid()) = user_id) with check ((select auth.uid()) = user_id)',
            $sql,
        );

        $this->assertSame('drop policy if exists "p" on "notes"', (new PolicyBuilder('notes', 'p'))->dropSql());

        $this->expectException(InvalidArgumentException::class);
        (new PolicyBuilder('notes; drop table users'))->using('true')->toSql();
    }

    public function test_policy_builder_rejects_inconsistent_clauses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INSERT policies only accept withCheck()');

        (new PolicyBuilder('notes'))->for('insert')->using('true')->toSql();
    }
}
