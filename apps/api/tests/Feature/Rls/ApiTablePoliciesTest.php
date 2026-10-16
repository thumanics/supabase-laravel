<?php

declare(strict_types=1);

namespace Tests\Feature\Rls;

use App\Models\Module;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\RlsManager;
use Tests\TestCase;

/**
 * Policies of module_records and the per-user tables served by /api only
 * (migration add_rls_policies_to_api_tables), proven at the database level:
 * raw SQL under `SET LOCAL ROLE authenticated` + claims, Eloquent through
 * Rls::asUser(), the grants, and the service role / classic /api routes that
 * must keep seeing everything.
 */
class ApiTablePoliciesTest extends TestCase
{
    use RefreshDatabase;

    private const API_TABLES = ['module_records', 'documents', 'notifications', 'activity_log', 'job_statuses', 'temporyfiles', 'user_languages'];

    /** Per-user tables that carry no grant for anon / authenticated: denied without a policy. */
    private const UNGRANTED_TABLES = ['conversations', 'messages', 'conversation_user', 'employees'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_rls_is_enabled_with_the_expected_policies_on_every_api_table(): void
    {
        $tables = collect(DB::select(<<<'SQL'
            select relname, relrowsecurity, relforcerowsecurity
            from pg_class
            where relnamespace = 'public'::regnamespace and relkind = 'r'
            SQL))->keyBy('relname');

        foreach (self::API_TABLES as $table) {
            $this->assertTrue($tables[$table]->relrowsecurity, "RLS must be enabled on {$table}");
            $this->assertFalse($tables[$table]->relforcerowsecurity, "RLS is not forced on {$table}: the owner (classic API) keeps every row");
        }

        $policies = collect(DB::select("select tablename, policyname, cmd, roles from pg_policies where schemaname = 'public'"));
        $byTable = fn (string $table): array => $policies->where('tablename', $table)->sortBy('cmd')->pluck('policyname', 'cmd')->all();

        $this->assertSame([
            'DELETE' => 'module_records_delete_module_allows_delete',
            'INSERT' => 'module_records_insert_module_allows_create',
            'SELECT' => 'module_records_select_module_visible',
            'UPDATE' => 'module_records_update_module_allows_edit_or_delete',
        ], $byTable('module_records'));

        foreach (['documents' => 'owner', 'temporyfiles' => 'owner', 'user_languages' => 'self_or_admin'] as $table => $suffix) {
            $this->assertSame([
                'DELETE' => "{$table}_delete_{$suffix}",
                'INSERT' => "{$table}_insert_{$suffix}",
                'SELECT' => "{$table}_select_{$suffix}",
                'UPDATE' => "{$table}_update_{$suffix}",
            ], $byTable($table));
        }

        $this->assertSame(['SELECT' => 'notifications_select_recipient', 'UPDATE' => 'notifications_update_recipient'], $byTable('notifications'));
        $this->assertSame(['SELECT' => 'activity_log_select_causer_or_admin'], $byTable('activity_log'));
        $this->assertSame(['SELECT' => 'job_statuses_select_owner'], $byTable('job_statuses'));

        // Every policy targets the authenticated role only: anon has none (deny by default).
        $policies->whereIn('tablename', self::API_TABLES)->each(
            fn ($policy) => $this->assertSame('{authenticated}', $policy->roles, $policy->policyname),
        );
    }

    public function test_a_member_reads_only_their_own_rows_in_direct_sql(): void
    {
        $member = $this->makeUser('user');
        $other = $this->makeUser('user');
        $admin = $this->makeUser('admin');
        $rows = $this->seedPerUserRows([$member, $other, $admin]);

        foreach (['documents', 'job_statuses', 'temporyfiles', 'user_languages'] as $table) {
            // Raw SQL, no package helper: BEGIN, SET LOCAL ROLE, claims, SELECT.
            $this->assertSame([$rows[$table][$member->id]], $this->directSql($member, "select id from {$table} order by id"), "{$table}: own row only");
            $this->assertSame([], $this->directSql($member, "select id from {$table} where user_id = {$other->id}"), "{$table}: nothing of the other");
            $this->assertSame([1], $this->directSql($member, "select count(*)::int from {$table}"));

            // Same through Eloquent / the query builder under Rls::asUser().
            $this->assertSame([$rows[$table][$member->id]], Rls::asUser($member, fn () => DB::table($table)->orderBy('id')->pluck('id')->all()));
            $this->assertSame(0, Rls::asUser($member, fn () => DB::table($table)->where('user_id', $other->id)->count()));
        }

        $this->assertSame([$rows['notifications'][$member->id]], $this->directSql($member, 'select id from notifications order by id'));
        $this->assertSame([], $this->directSql($member, "select id from notifications where notifiable_id = {$other->id}"));
        $this->assertSame([$rows['activity_log'][$member->id]], $this->directSql($member, 'select id from activity_log order by id'));
        $this->assertSame([], $this->directSql($member, "select id from activity_log where causer_id = {$other->id}"));

        // An administrator reads every activity entry and every user's languages (ActivityLogController, UserLanguageController)...
        $this->assertSame([3], $this->directSql($admin, 'select count(*)::int from activity_log'));
        $this->assertSame([3], $this->directSql($admin, 'select count(*)::int from user_languages'));
        // ...but documents, notifications, jobs and uploads of other accounts stay theirs (no admin rule in those controllers).
        foreach (['documents', 'notifications', 'job_statuses', 'temporyfiles'] as $table) {
            $this->assertSame([1], $this->directSql($admin, "select count(*)::int from {$table}"), "{$table}: an administrator reads their own rows only");
        }
    }

    public function test_an_owner_writes_their_own_rows_only(): void
    {
        $member = $this->makeUser('user');
        $other = $this->makeUser('user');
        $rows = $this->seedPerUserRows([$member, $other]);

        foreach (['documents', 'temporyfiles', 'user_languages'] as $table) {
            $otherId = $rows[$table][$other->id];
            $this->assertSame(0, Rls::asUser($member, fn () => DB::table($table)->where('id', $otherId)->update(['updated_at' => now()])), "{$table}: another's row is not updated");
            $this->assertSame(0, Rls::asUser($member, fn () => DB::table($table)->where('id', $otherId)->delete()), "{$table}: another's row is not deleted");
            $this->assertSame(1, Rls::asUser($member, fn () => DB::table($table)->where('id', $rows[$table][$member->id])->update(['updated_at' => now()])), "{$table}: own row updated");
        }

        $this->assertTrue(Rls::asUser($member, fn () => DB::table('documents')->insert($this->documentRow($member, 'mine'))));

        // WITH CHECK: a row for somebody else, or moved to somebody else, is refused.
        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('documents')->insert($this->documentRow($other, 'forged'))));
        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('documents')->where('id', $rows['documents'][$member->id])->update(['user_id' => $other->id])));
        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('temporyfiles')->insert($this->temporaryFileRow($other))));
        $portuguese = $this->languageId('pt');
        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('user_languages')->insert(['user_id' => $other->id, 'language_id' => $portuguese, 'created_at' => now(), 'updated_at' => now()])));

        $this->assertSame(1, Rls::asUser($member, fn () => DB::table('documents')->where('id', $rows['documents'][$member->id])->delete()));

        $this->assertSame(0, DB::table('documents')->where('slug', 'forged')->count());
        $this->assertSame(1, DB::table('documents')->where('slug', 'mine')->where('user_id', $member->id)->count());
        $this->assertSame($other->id, (int) DB::table('documents')->where('id', $rows['documents'][$other->id])->value('user_id'));
        $this->assertSame(1, DB::table('temporyfiles')->where('user_id', $other->id)->count());
    }

    public function test_an_administrator_manages_any_users_languages(): void
    {
        $admin = $this->makeUser('admin');
        $member = $this->makeUser('user');
        $rows = $this->seedPerUserRows([$admin, $member]);

        $portuguese = $this->languageId('pt');

        $this->assertSame(1, Rls::asUser($admin, fn () => DB::table('user_languages')->where('id', $rows['user_languages'][$member->id])->update(['is_preferred' => true])));
        $this->assertTrue(Rls::asUser($admin, fn () => DB::table('user_languages')->insert(['user_id' => $member->id, 'language_id' => $portuguese, 'created_at' => now(), 'updated_at' => now()])));
        $this->assertSame(2, Rls::asUser($admin, fn () => DB::table('user_languages')->where('user_id', $member->id)->delete()));

        $this->assertSame(0, DB::table('user_languages')->where('user_id', $member->id)->count());
    }

    public function test_a_recipient_marks_their_notifications_read_and_nothing_else(): void
    {
        $member = $this->makeUser('user');
        $other = $this->makeUser('user');
        $rows = $this->seedPerUserRows([$member, $other]);

        // Column-level UPDATE grant: read_at (and the updated_at the query builder writes).
        $updatable = collect(DB::select(<<<'SQL'
            select column_name from information_schema.column_privileges
            where grantee = 'authenticated' and table_schema = 'public' and table_name = 'notifications' and privilege_type = 'UPDATE'
            SQL))->pluck('column_name')->sort()->values()->all();
        $this->assertSame(['read_at', 'updated_at'], $updatable);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'notifications', 'insert') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'notifications', 'delete') as ok")->ok);

        // UserNotificationsController::markAsRead, as the recipient's role.
        $this->assertSame(1, Rls::asUser($member, fn () => DB::table('notifications')->where('id', $rows['notifications'][$member->id])->whereNull('read_at')->update(['read_at' => now(), 'updated_at' => now()])));
        $this->assertSame(0, Rls::asUser($member, fn () => DB::table('notifications')->where('id', $rows['notifications'][$other->id])->update(['read_at' => now(), 'updated_at' => now()])));

        // Direct SQL: the payload is not writable, neither are inserts and deletes.
        $own = $rows['notifications'][$member->id];
        foreach ([
            "update notifications set data = '{}' where id = '{$own}'",
            "insert into notifications (id, type, notifiable_type, notifiable_id, data, created_at, updated_at) values ('".Str::uuid()."', 'x', 'App\\Models\\User', {$member->id}, '{}', now(), now())",
            "delete from notifications where id = '{$own}'",
        ] as $sql) {
            $exception = $this->directSqlFailure($member, $sql);
            $this->assertNotNull($exception, "{$sql}: must be refused");
            $this->assertSame('42501', $exception->errorInfo[0] ?? null, $sql);
            $this->assertStringContainsString('permission denied', $exception->getMessage(), $sql);
        }

        $this->assertNotNull(DB::table('notifications')->where('id', $own)->value('read_at'));
        $this->assertNull(DB::table('notifications')->where('id', $rows['notifications'][$other->id])->value('read_at'));
        $this->assertSame(2, DB::table('notifications')->count());
    }

    public function test_activity_log_and_job_statuses_are_read_only_for_users(): void
    {
        $member = $this->makeUser('user');
        $admin = $this->makeUser('admin');
        $rows = $this->seedPerUserRows([$member, $admin]);

        foreach ([$member, $admin] as $user) {
            foreach ([
                "update activity_log set description = 'forged' where id = {$rows['activity_log'][$user->id]}",
                "insert into activity_log (description, causer_type, causer_id, created_at, updated_at) values ('forged', 'App\\Models\\User', {$user->id}, now(), now())",
                "delete from activity_log where id = {$rows['activity_log'][$user->id]}",
                "update job_statuses set status = 'finished' where id = {$rows['job_statuses'][$user->id]}",
                "insert into job_statuses (type, user_id, created_at, updated_at) values ('forged', {$user->id}, now(), now())",
                "delete from job_statuses where id = {$rows['job_statuses'][$user->id]}",
            ] as $sql) {
                $exception = $this->directSqlFailure($user, $sql);
                $this->assertNotNull($exception, "{$sql}: must be refused");
                $this->assertSame('42501', $exception->errorInfo[0] ?? null, $sql);
            }
        }

        $this->assertSame(2, DB::table('activity_log')->count());
        $this->assertSame(2, DB::table('job_statuses')->count());
    }

    public function test_module_records_follow_the_visibility_and_actions_of_their_module(): void
    {
        $member = $this->makeUser('user');
        $admin = $this->makeUser('admin');

        $open = $this->module('invoices', ['roles' => []]);
        $adminOnly = $this->module('payroll', ['roles' => ['admin']]);
        $disabled = $this->module('archive', ['roles' => [], 'is_enabled' => false]);
        $trashed = $this->module('legacy', ['roles' => []]);
        $trashed->delete();
        $frozen = $this->module('ledger', ['roles' => [], 'actions' => ['create' => false, 'edit' => false, 'delete' => false]]);
        $editable = $this->module('notes', ['roles' => [], 'actions' => ['create' => true, 'edit' => true, 'delete' => false]]);

        $ids = [];
        foreach ([$open, $adminOnly, $disabled, $trashed, $frozen, $editable] as $module) {
            $ids[$module->slug] = DB::table('module_records')->insertGetId(['module_id' => $module->id, 'data' => '{"reference": "'.$module->slug.'"}', 'created_at' => now(), 'updated_at' => now()]);
        }

        // Reads: ModuleRecordController::guard + Module::isVisibleTo.
        $this->assertSame([$ids['invoices'], $ids['ledger'], $ids['notes']], $this->directSql($member, 'select id from module_records order by id'));
        $this->assertSame([$ids['invoices'], $ids['payroll'], $ids['ledger'], $ids['notes']], $this->directSql($admin, 'select id from module_records order by id'));
        $this->assertSame([], $this->directSql($member, "select id from module_records where module_id = {$adminOnly->id}"));
        $this->assertSame([], $this->directSql($admin, "select id from module_records where module_id in ({$disabled->id}, {$trashed->id})"), 'a disabled or trashed module is closed to administrators too');

        // Writes: Module::allowsAction (config modules.default_actions when unset).
        $this->assertTrue(Rls::asUser($member, fn () => DB::table('module_records')->insert($this->recordRow($open, $member))));
        $this->assertSame(1, Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ids['invoices'])->update(['data' => '{"reference": "edited"}'])));
        $this->assertSame(1, Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ids['invoices'])->update(['deleted_at' => now()])), 'soft delete');
        $this->assertSame(1, Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ids['invoices'])->delete()), 'hard delete');

        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('module_records')->insert($this->recordRow($adminOnly, $member))), 'invisible module');
        $this->assertRlsViolation(fn () => Rls::asUser($admin, fn () => DB::table('module_records')->insert($this->recordRow($disabled, $admin))), 'disabled module');
        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('module_records')->insert($this->recordRow($frozen, $member))), 'create disabled');
        $this->assertSame(0, Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ids['ledger'])->update(['data' => '{}'])), 'edit disabled');
        $this->assertSame(0, Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ids['ledger'])->delete()), 'delete disabled');
        $this->assertSame(0, Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ids['payroll'])->delete()), 'invisible module');

        // notes: edit allowed, delete not. A soft delete is an UPDATE that sets deleted_at.
        $this->assertSame(1, Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ids['notes'])->update(['data' => '{"reference": "edited"}'])));
        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ids['notes'])->update(['deleted_at' => now()])), 'soft delete needs the delete action');
        $this->assertSame(0, Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ids['notes'])->delete()));

        $this->assertSame(1, DB::table('module_records')->where('module_id', $open->id)->count(), 'the member\'s own insert survives, the fixture row was deleted');
        $this->assertSame('{"reference": "edited"}', DB::table('module_records')->where('id', $ids['notes'])->value('data'));
        $this->assertNull(DB::table('module_records')->where('id', $ids['notes'])->value('deleted_at'));
        $this->assertSame('{"reference": "ledger"}', DB::table('module_records')->where('id', $ids['ledger'])->value('data'));
    }

    public function test_the_anonymous_role_reads_no_row_of_any_api_table(): void
    {
        $member = $this->makeUser('user');
        $this->seedPerUserRows([$member]);
        $module = $this->module('invoices', ['roles' => []]);
        DB::table('module_records')->insert($this->recordRow($module, $member));

        $this->assertSame(0, Rls::asAnonymous(fn () => DB::table('module_records')->count()), 'module_records: anon has no policy');

        foreach (array_diff(self::API_TABLES, ['module_records']) as $table) {
            $this->assertPermissionDenied(fn () => Rls::asAnonymous(fn () => DB::table($table)->count()), "{$table}: anon is not granted");
        }
    }

    public function test_per_user_tables_without_grant_are_denied_to_the_user_roles(): void
    {
        $member = $this->makeUser('user');
        $admin = $this->makeUser('admin');

        foreach (self::UNGRANTED_TABLES as $table) {
            $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', '{$table}', 'select') as ok")->ok, $table);
            $this->assertFalse(DB::selectOne("select has_table_privilege('anon', '{$table}', 'select') as ok")->ok, $table);

            foreach ([$member, $admin] as $user) {
                $exception = $this->directSqlFailure($user, "select count(*) from {$table}");
                $this->assertNotNull($exception, "{$table}: must be denied");
                $this->assertSame('42501', $exception->errorInfo[0] ?? null, $table);
            }
            $this->assertPermissionDenied(fn () => Rls::asAnonymous(fn () => DB::table($table)->count()), $table);
        }
    }

    public function test_sync_grants_keeps_the_configured_privileges(): void
    {
        $granted = Rls::syncGrants();
        $this->assertSame(['anon', 'authenticated'], $granted['module_records']);
        foreach (array_diff(self::API_TABLES, ['module_records']) as $table) {
            $this->assertSame(['authenticated'], $granted[$table], $table);
        }

        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'notifications', 'update') as ok")->ok, 'no whole-table UPDATE on notifications');
        $this->assertTrue(DB::selectOne("select has_column_privilege('authenticated', 'notifications', 'read_at', 'update') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_column_privilege('authenticated', 'notifications', 'data', 'update') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'activity_log', 'insert') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'job_statuses', 'insert') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_table_privilege('authenticated', 'documents', 'delete') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_table_privilege('authenticated', 'module_records', 'delete') as ok")->ok);
    }

    public function test_the_service_role_jobs_and_the_classic_api_keep_seeing_every_row(): void
    {
        $member = $this->makeUser('user');
        $other = $this->makeUser('user');
        $admin = $this->makeUser('admin');
        $this->seedPerUserRows([$member, $other, $admin]);
        $module = $this->module('invoices', ['roles' => ['admin']]);
        DB::table('module_records')->insert($this->recordRow($module, $admin));
        DB::table('module_records')->insert($this->recordRow($module, $admin));

        // The service role (observers, jobs run through Rls::asService()).
        foreach (self::API_TABLES as $table) {
            $expected = $table === 'module_records' ? 2 : 3;
            $this->assertSame($expected, Rls::asService(fn () => DB::table($table)->count()), $table);
        }
        $this->assertSame(3, Rls::asService(fn () => DB::table('documents')->update(['updated_at' => now()])));

        // Outside any RLS context (queue workers, commands, /api): the connection role owns the tables.
        $this->assertFalse(Rls::active());
        $this->assertSame(3, DB::table('notifications')->count());
        $this->assertSame(2, DB::table('module_records')->count());

        // The classic /api routes do not carry the rls middleware: each
        // controller applies its own scope on the whole table.
        Sanctum::actingAs($admin, ['*'], 'sanctum');
        $this->getJson('/api/activity-logs')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/modules/invoices/records')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/notifications')->assertOk()->assertJsonCount(1, 'data');

        Sanctum::actingAs($member, ['*'], 'sanctum');
        $this->getJson('/api/activity-logs')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/notifications')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/user-jobs')->assertOk()->assertJsonCount(1);
        $this->getJson('/api/documents')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/modules/invoices/records')->assertForbidden();
    }

    public function test_the_migration_is_reversible(): void
    {
        // The migration itself (not "the last one"): its DDL is rolled back with the test transaction.
        $migration = $this->migration();

        $migration->down();

        $this->assertSame(0, DB::table('pg_policies')->where('schemaname', 'public')->whereIn('tablename', self::API_TABLES)->count());
        foreach (self::API_TABLES as $table) {
            $this->assertFalse(DB::selectOne("select relrowsecurity from pg_class where oid = '{$table}'::regclass")->relrowsecurity);
        }
        // Grants as before the migration: internal tables whole to both user roles, documents to none.
        $this->assertTrue(DB::selectOne("select has_table_privilege('anon', 'notifications', 'insert') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_table_privilege('authenticated', 'activity_log', 'delete') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_table_privilege('anon', 'job_statuses', 'update') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'documents', 'select') as ok")->ok);

        $migration->up();

        $this->assertSame(20, DB::table('pg_policies')->where('schemaname', 'public')->whereIn('tablename', self::API_TABLES)->count());
        $this->assertFalse(DB::selectOne("select has_table_privilege('anon', 'notifications', 'select') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'notifications', 'update') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_column_privilege('authenticated', 'notifications', 'read_at', 'update') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_table_privilege('authenticated', 'documents', 'select') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_table_privilege('authenticated', 'job_statuses', 'select') as ok")->ok);
    }

    private function migration(): Migration
    {
        $migration = require base_path('database/migrations/2026_10_16_110000_add_rls_policies_to_api_tables.php');
        $this->assertInstanceOf(Migration::class, $migration);

        return $migration;
    }

    /**
     * Runs one statement the way an external SQL client would, without the
     * package helpers: BEGIN, SET LOCAL ROLE authenticated, the claims GUC.
     *
     * @return list<mixed> first column of every row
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

    /**
     * Runs one statement like directSql() and returns the database error, or
     * null when it succeeded. A failing statement aborts the savepoint, which
     * also undoes SET LOCAL ROLE.
     */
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

    private function assertRlsViolation(callable $write, string $message = ''): void
    {
        try {
            $write();
            $this->fail('WITH CHECK violation expected'.($message === '' ? '' : ": {$message}"));
        } catch (QueryException $exception) {
            $this->assertStringContainsString('row-level security policy', $exception->getMessage(), $message);
        }
    }

    private function assertPermissionDenied(callable $read, string $message = ''): void
    {
        try {
            $read();
            $this->fail('permission denied expected'.($message === '' ? '' : ": {$message}"));
        } catch (QueryException $exception) {
            $this->assertSame('42501', $exception->errorInfo[0] ?? null, $message);
            $this->assertStringContainsString('permission denied', $exception->getMessage(), $message);
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'is_blocked' => false, 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    /**
     * One row per user in every per-user table, inserted as the connection role.
     *
     * @param  list<User>  $users
     * @return array<string, array<int, int|string>> table => user id => row id
     */
    private function seedPerUserRows(array $users): array
    {
        $now = now();
        $rows = [];
        $languageId = $this->languageId('fr');

        foreach ($users as $user) {
            $rows['documents'][$user->id] = DB::table('documents')->insertGetId($this->documentRow($user, 'doc-'.$user->id));
            $rows['temporyfiles'][$user->id] = DB::table('temporyfiles')->insertGetId($this->temporaryFileRow($user));
            $rows['user_languages'][$user->id] = DB::table('user_languages')->insertGetId(['user_id' => $user->id, 'language_id' => $languageId, 'is_preferred' => true, 'created_at' => $now, 'updated_at' => $now]);
            $rows['job_statuses'][$user->id] = DB::table('job_statuses')->insertGetId(['type' => 'App\\Jobs\\ProcessDocumentUploads', 'status' => 'queued', 'user_id' => $user->id, 'created_at' => $now, 'updated_at' => $now]);
            $rows['activity_log'][$user->id] = DB::table('activity_log')->insertGetId(['log_name' => 'default', 'description' => 'logged in', 'event' => 'login', 'causer_type' => User::class, 'causer_id' => $user->id, 'created_at' => $now, 'updated_at' => $now]);
            $rows['notifications'][$user->id] = $id = (string) Str::uuid();
            DB::table('notifications')->insert(['id' => $id, 'type' => 'App\\Notifications\\UserSpecificNotification', 'notifiable_type' => User::class, 'notifiable_id' => $user->id, 'data' => '{"message": "hello"}', 'created_at' => $now, 'updated_at' => $now]);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function documentRow(User $owner, string $slug): array
    {
        return ['slug' => $slug, 'name' => $slug, 'allias_name' => 'dir_'.$slug, 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()];
    }

    /**
     * @return array<string, mixed>
     */
    private function temporaryFileRow(User $owner): array
    {
        return ['user_id' => $owner->id, 'original_name' => 'photo.png', 'path' => 'uploads/'.$owner->id.'/photo.png', 'created_at' => now(), 'updated_at' => now()];
    }

    /**
     * @return array<string, mixed>
     */
    private function recordRow(Module $module, User $author): array
    {
        return ['module_id' => $module->id, 'data' => '{"reference": "new"}', 'created_by' => $author->id, 'created_at' => now(), 'updated_at' => now()];
    }

    private function languageId(string $code): int
    {
        $id = DB::table('languages')->where('code', $code)->value('id');

        return $id !== null ? (int) $id : DB::table('languages')->insertGetId(['code' => $code, 'name' => strtoupper($code), 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function module(string $slug, array $overrides = []): Module
    {
        return Module::create(array_merge([
            'slug' => $slug,
            'label' => ucfirst($slug),
            'label_singular' => ucfirst($slug),
            'data_source' => 'managed',
            'roles' => [],
            'is_enabled' => true,
            'actions' => ['create' => true, 'edit' => true, 'delete' => true],
            'fields' => [['key' => 'reference', 'label' => 'Reference', 'type' => 'text', 'order' => 0]],
        ], $overrides));
    }
}
