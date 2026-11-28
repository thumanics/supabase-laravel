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
use Tests\Feature\Rls\Support\CountRowsJob;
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

    private const API_TABLES = ['module_records', 'documents', 'notifications', 'activity_log', 'job_statuses', 'temporyfiles', 'user_languages', 'otps', 'personal_access_tokens'];

    /** Tables with a user_id column (seeded one row per user). */
    private const OWNER_TABLES = ['documents', 'job_statuses', 'temporyfiles', 'user_languages', 'otps'];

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

        foreach (['documents' => 'owner', 'user_languages' => 'self_or_admin'] as $table => $suffix) {
            $this->assertSame([
                'DELETE' => "{$table}_delete_{$suffix}",
                'INSERT' => "{$table}_insert_{$suffix}",
                'SELECT' => "{$table}_select_{$suffix}",
                'UPDATE' => "{$table}_update_{$suffix}",
            ], $byTable($table));
        }

        $this->assertSame([
            'DELETE' => 'temporyfiles_delete_owner_unconfirmed',
            'INSERT' => 'temporyfiles_insert_owner_unconfirmed',
            'SELECT' => 'temporyfiles_select_owner',
            'UPDATE' => 'temporyfiles_update_owner_unconfirmed',
        ], $byTable('temporyfiles'));

        $this->assertSame(['SELECT' => 'notifications_select_recipient', 'UPDATE' => 'notifications_update_recipient'], $byTable('notifications'));
        $this->assertSame(['SELECT' => 'activity_log_select_causer_or_admin'], $byTable('activity_log'));
        $this->assertSame(['SELECT' => 'job_statuses_select_owner'], $byTable('job_statuses'));
        $this->assertSame(['SELECT' => 'otps_select_owner'], $byTable('otps'));
        $this->assertSame(['SELECT' => 'personal_access_tokens_select_owner'], $byTable('personal_access_tokens'));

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

        foreach (self::OWNER_TABLES as $table) {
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
        $this->assertSame([$rows['personal_access_tokens'][$member->id]], $this->directSql($member, 'select id from personal_access_tokens order by id'));
        $this->assertSame([], $this->directSql($member, "select id from personal_access_tokens where tokenable_id = {$other->id}"));

        // An administrator reads every activity entry and every user's languages (ActivityLogController, UserLanguageController)...
        $this->assertSame([3], $this->directSql($admin, 'select count(*)::int from activity_log'));
        $this->assertSame([3], $this->directSql($admin, 'select count(*)::int from user_languages'));
        // ...but documents, notifications, jobs, uploads, codes and tokens of other accounts stay theirs (no admin rule there).
        foreach (['documents', 'notifications', 'job_statuses', 'temporyfiles', 'otps', 'personal_access_tokens'] as $table) {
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
                // otps and personal_access_tokens: read by the owner, written by the login flow and Sanctum outside any RLS context.
                "update otps set status = 1 where id = '{$rows['otps'][$user->id]}'",
                "insert into otps (id, user_id, code, ip_address, created_at, updated_at) values ('".Str::uuid()."', {$user->id}, 'forged', '127.0.0.1', now(), now())",
                "delete from otps where id = '{$rows['otps'][$user->id]}'",
                "update personal_access_tokens set abilities = '[\"*\"]' where id = {$rows['personal_access_tokens'][$user->id]}",
                "insert into personal_access_tokens (tokenable_type, tokenable_id, name, token, created_at, updated_at) values ('App\\Models\\User', {$user->id}, 'forged', '".Str::random(64)."', now(), now())",
                "delete from personal_access_tokens where id = {$rows['personal_access_tokens'][$user->id]}",
            ] as $sql) {
                $exception = $this->directSqlFailure($user, $sql);
                $this->assertNotNull($exception, "{$sql}: must be refused");
                $this->assertSame('42501', $exception->errorInfo[0] ?? null, $sql);
            }
        }

        $this->assertSame(2, DB::table('activity_log')->count());
        $this->assertSame(2, DB::table('job_statuses')->count());
        $this->assertSame(2, DB::table('otps')->count());
        $this->assertSame(2, DB::table('personal_access_tokens')->count());
    }

    public function test_the_login_flow_and_sanctum_keep_writing_codes_and_tokens_outside_any_rls_context(): void
    {
        $member = $this->makeUser('user');

        // Sanctum issues, touches and revokes tokens as the connection role (auth guard, /api).
        $member->createToken('spa');
        $this->assertSame(1, DB::table('personal_access_tokens')->where('tokenable_id', $member->id)->count());
        $this->assertSame(1, $member->tokens()->update(['last_used_at' => now()]));
        $this->assertSame(1, $member->tokens()->delete());

        // The OTP flow writes the codes the same way (CreateOtp, AttemptOtp, SecondFactorSession).
        $otp = $member->otps()->create(['code' => 'hashed', 'ip_address' => '127.0.0.1']);
        $this->assertSame(1, $member->otps()->where('id', $otp->getKey())->update(['attempts' => 1]));
        $this->assertSame(1, $member->otps()->delete());

        // Under the service role too (HandleBlockStatusChange through UserObserver).
        $member->createToken('spa');
        $this->assertSame(1, Rls::asService(fn (): int => $member->tokens()->delete()));
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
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

    public function test_a_member_creates_module_records_for_themselves_and_never_moves_a_row(): void
    {
        $member = $this->makeUser('user');
        $other = $this->makeUser('user');
        $open = $this->module('invoices', ['roles' => []]);
        $frozen = $this->module('ledger', ['roles' => [], 'actions' => ['create' => false, 'edit' => true, 'delete' => true]]);
        $mine = DB::table('module_records')->insertGetId($this->recordRow($open, $member));

        // INSERT: created_by is the account itself (ModuleRecordController::store) or null, never somebody else.
        $this->assertTrue(Rls::asUser($member, fn () => DB::table('module_records')->insert($this->recordRow($open, $member))));
        $this->assertTrue(Rls::asUser($member, fn () => DB::table('module_records')->insert(['created_by' => null] + $this->recordRow($open, $member))));
        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('module_records')->insert($this->recordRow($open, $other))), 'a row attributed to another account');
        $this->assertNull($this->directSqlFailure($member, "insert into module_records (module_id, data, created_by, created_at, updated_at) values ({$open->id}, '{}', {$member->id}, now(), now())"));
        $exception = $this->directSqlFailure($member, "insert into module_records (module_id, data, created_by, created_at, updated_at) values ({$open->id}, '{}', {$other->id}, now(), now())");
        $this->assertNotNull($exception);
        $this->assertStringContainsString('row-level security policy', $exception->getMessage());

        // UPDATE: only data, deleted_at and updated_at are granted (config rls.grants.exposed.module_records).
        $updatable = collect(DB::select(<<<'SQL'
            select column_name from information_schema.column_privileges
            where grantee = 'authenticated' and table_schema = 'public' and table_name = 'module_records' and privilege_type = 'UPDATE'
            SQL))->pluck('column_name')->sort()->values()->all();
        $this->assertSame(['data', 'deleted_at', 'updated_at'], $updatable);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'module_records', 'update') as ok")->ok, 'no whole-table UPDATE');

        foreach ([
            "update module_records set created_by = {$other->id} where id = {$mine}",
            "update module_records set created_by = null where id = {$mine}",
            "update module_records set module_id = {$frozen->id} where id = {$mine}",
            "update module_records set created_at = now() where id = {$mine}",
            "update module_records set id = 999999 where id = {$mine}",
        ] as $sql) {
            $exception = $this->directSqlFailure($member, $sql);
            $this->assertNotNull($exception, "{$sql}: must be refused");
            $this->assertSame('42501', $exception->errorInfo[0] ?? null, $sql);
            $this->assertStringContainsString('permission denied', $exception->getMessage(), $sql);
        }
        $this->assertPermissionDenied(fn () => Rls::asUser($member, fn () => DB::table('module_records')->where('id', $mine)->update(['module_id' => $frozen->id])), 'moved to a module whose create is disabled');
        $this->assertPermissionDenied(fn () => Rls::asUser($member, fn () => DB::table('module_records')->where('id', $mine)->update(['created_by' => $other->id])));
        $this->assertSame(1, Rls::asUser($member, fn () => DB::table('module_records')->where('id', $mine)->update(['data' => '{"reference": "edited"}', 'updated_at' => now()])));

        $row = DB::table('module_records')->where('id', $mine)->first();
        $this->assertSame($open->id, (int) $row->module_id);
        $this->assertSame($member->id, (int) $row->created_by);
        $this->assertSame('{"reference": "edited"}', $row->data);
        $this->assertSame(0, DB::table('module_records')->where('created_by', $other->id)->count());
        $this->assertSame(4, DB::table('module_records')->where('module_id', $open->id)->count(), 'the fixture row and the three inserts for oneself');
    }

    public function test_module_records_of_a_resource_backed_module_or_of_malformed_roles_are_closed(): void
    {
        $member = $this->makeUser('user');
        $admin = $this->makeUser('admin');
        $managed = $this->module('invoices', ['roles' => []]);
        // ModuleRecordController::guard answers 400 to every record endpoint of a resource-backed module.
        $resource = $this->module('accounts', ['roles' => [], 'data_source' => 'resource', 'resource' => 'users']);
        $malformed = $this->module('team', ['roles' => []]);
        $ids = [];
        foreach ([$managed, $resource, $malformed] as $module) {
            $ids[$module->slug] = DB::table('module_records')->insertGetId($this->recordRow($module, $admin));
        }
        // `roles` as a JSON object or a scalar is unreachable through ModuleRequest (a list is
        // required); the policy must not fail with 22023 on it, but close the module to members.
        DB::table('modules')->where('id', $malformed->id)->update(['roles' => '{"team": "user"}']);

        $this->assertSame([$ids['invoices']], $this->directSql($member, 'select id from module_records order by id'));
        $this->assertSame([$ids['invoices'], $ids['team']], $this->directSql($admin, 'select id from module_records order by id'));
        DB::table('modules')->where('id', $malformed->id)->update(['roles' => '"user"']);
        $this->assertSame([$ids['invoices']], $this->directSql($member, 'select id from module_records order by id'));
        // The JSON literal null (not an SQL NULL) is closed too, unlike Module::isVisibleTo().
        DB::table('modules')->where('id', $malformed->id)->update(['roles' => 'null']);
        $this->assertSame([$ids['invoices']], $this->directSql($member, 'select id from module_records order by id'));
        DB::table('modules')->where('id', $malformed->id)->update(['roles' => '["user"]']);
        $this->assertSame([$ids['invoices'], $ids['team']], $this->directSql($member, 'select id from module_records order by id'));

        foreach ([$member, $admin] as $user) {
            $this->assertRlsViolation(fn () => Rls::asUser($user, fn () => DB::table('module_records')->insert($this->recordRow($resource, $user))), 'resource-backed module');
            $this->assertSame(0, Rls::asUser($user, fn () => DB::table('module_records')->where('id', $ids['accounts'])->update(['data' => '{}'])));
            $this->assertSame(0, Rls::asUser($user, fn () => DB::table('module_records')->where('id', $ids['accounts'])->delete()));
        }
        $this->assertSame(1, DB::table('module_records')->where('module_id', $resource->id)->count());

        // ModuleRequest: `roles` is a list of role names, so the shape above never reaches the database.
        Sanctum::actingAs($admin, ['*'], 'sanctum');
        $definition = ['label' => 'Squad', 'fields' => [['key' => 'reference', 'label' => 'Reference', 'type' => 'text', 'order' => 0, 'required' => false, 'showInTable' => true]]];
        $this->postJson('/api/modules', $definition + ['roles' => ['team' => 'user']])->assertStatus(422)->assertJsonValidationErrors(['roles']);
        $this->postJson('/api/modules', $definition + ['roles' => 'user'])->assertStatus(422)->assertJsonValidationErrors(['roles']);
        $this->postJson('/api/modules', $definition + ['roles' => ['user']])->assertCreated();
        $this->assertSame('["user"]', DB::table('modules')->where('slug', 'squad')->value('roles'));
    }

    public function test_a_soft_delete_with_the_delete_action_alone_keeps_the_data_of_the_row(): void
    {
        $member = $this->makeUser('user');
        $trashOnly = $this->module('tickets', ['roles' => [], 'actions' => ['create' => false, 'edit' => false, 'delete' => true]]);
        $editable = $this->module('notes', ['roles' => [], 'actions' => ['create' => false, 'edit' => true, 'delete' => true]]);
        $ticket = DB::table('module_records')->insertGetId($this->recordRow($trashOnly, $member));
        $note = DB::table('module_records')->insertGetId($this->recordRow($editable, $member));

        // delete only: the row may be trashed, not rewritten on the way.
        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ticket)->update(['data' => '{"reference": "rewritten"}', 'deleted_at' => now()])), 'data rewritten while trashing');
        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ticket)->update(['data' => '{"reference": "rewritten"}'])), 'edit disabled (the delete action opens the row to UPDATE, WITH CHECK refuses the new document)');
        $exception = $this->directSqlFailure($member, "update module_records set data = '{}', deleted_at = now() where id = {$ticket}");
        $this->assertNotNull($exception);
        $this->assertStringContainsString('row-level security policy', $exception->getMessage());
        $this->assertSame(1, Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ticket)->update(['deleted_at' => now(), 'updated_at' => now()])), 'soft delete');
        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('module_records')->where('id', $ticket)->update(['data' => '{}'])), 'a trashed row is not rewritten either');

        // edit and delete: the document may change along with the soft delete (the edit action covers it).
        $this->assertSame(1, Rls::asUser($member, fn () => DB::table('module_records')->where('id', $note)->update(['data' => '{"reference": "closed"}', 'deleted_at' => now()])));

        $this->assertSame('{"reference": "new"}', DB::table('module_records')->where('id', $ticket)->value('data'));
        $this->assertNotNull(DB::table('module_records')->where('id', $ticket)->value('deleted_at'));
        $this->assertSame('{"reference": "closed"}', DB::table('module_records')->where('id', $note)->value('data'));

        // The SECURITY DEFINER helper behind that check answers for visible rows only (no oracle
        // on other modules' documents) and is not callable by anon.
        $payroll = DB::table('module_records')->insertGetId($this->recordRow($this->module('payroll', ['roles' => ['admin']]), $member));
        $this->assertSame([true], $this->directSql($member, "select public.module_record_data_unchanged({$ticket}, '{\"reference\": \"new\"}')"));
        $this->assertSame([false], $this->directSql($member, "select public.module_record_data_unchanged({$ticket}, '{\"reference\": \"other\"}')"));
        $this->assertSame([false], $this->directSql($member, "select public.module_record_data_unchanged({$payroll}, '{\"reference\": \"new\"}')"), 'invisible module: false even with the right document');
        $this->assertSame([false], $this->directSql($member, "select public.module_record_data_unchanged(999999, '{}')"));
        $this->assertPermissionDenied(fn () => Rls::asAnonymous(fn () => DB::select("select public.module_record_data_unchanged({$ticket}, '{}')")), 'anon may not call the helper');
    }

    public function test_an_owner_touches_their_unconfirmed_uploads_only(): void
    {
        $member = $this->makeUser('user');
        $pending = DB::table('temporyfiles')->insertGetId($this->temporaryFileRow($member));
        $confirmed = DB::table('temporyfiles')->insertGetId(['confirmed' => true] + $this->temporaryFileRow($member));

        // Both are readable (FileUploadController::userFiles filters on confirmed = false itself)...
        $this->assertSame([$pending, $confirmed], $this->directSql($member, 'select id from temporyfiles order by id'));

        // ...but only the pending one is written or deleted (deleteFile), and an upload is created unconfirmed.
        $this->assertSame(1, Rls::asUser($member, fn () => DB::table('temporyfiles')->where('id', $pending)->update(['original_name' => 'renamed.png'])));
        $this->assertSame(0, Rls::asUser($member, fn () => DB::table('temporyfiles')->where('id', $confirmed)->update(['original_name' => 'renamed.png'])));
        $this->assertSame(0, Rls::asUser($member, fn () => DB::table('temporyfiles')->where('id', $confirmed)->delete()));
        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('temporyfiles')->where('id', $pending)->update(['confirmed' => true])), 'confirming is not a user write');
        $this->assertRlsViolation(fn () => Rls::asUser($member, fn () => DB::table('temporyfiles')->insert(['confirmed' => true] + $this->temporaryFileRow($member))), 'an upload is created unconfirmed');
        $this->assertSame(1, Rls::asUser($member, fn () => DB::table('temporyfiles')->where('id', $pending)->delete()));

        $this->assertSame(0, DB::table('temporyfiles')->where('id', $pending)->count());
        $this->assertSame('photo.png', DB::table('temporyfiles')->where('id', $confirmed)->value('original_name'));
        $this->assertSame(1, DB::table('temporyfiles')->where('user_id', $member->id)->count());
    }

    public function test_the_anonymous_role_reads_no_row_of_any_api_table(): void
    {
        $member = $this->makeUser('user');
        $this->seedPerUserRows([$member]);
        $module = $this->module('invoices', ['roles' => []]);
        DB::table('module_records')->insert($this->recordRow($module, $member));

        foreach (self::API_TABLES as $table) {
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
        foreach (self::API_TABLES as $table) {
            $this->assertSame(['authenticated'], $granted[$table], $table);
        }

        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'module_records', 'update') as ok")->ok, 'no whole-table UPDATE on module_records');
        $this->assertTrue(DB::selectOne("select has_column_privilege('authenticated', 'module_records', 'data', 'update') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_column_privilege('authenticated', 'module_records', 'module_id', 'update') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_column_privilege('authenticated', 'module_records', 'created_by', 'update') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('anon', 'module_records', 'select') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'notifications', 'update') as ok")->ok, 'no whole-table UPDATE on notifications');
        $this->assertTrue(DB::selectOne("select has_column_privilege('authenticated', 'notifications', 'read_at', 'update') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_column_privilege('authenticated', 'notifications', 'data', 'update') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'activity_log', 'insert') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'job_statuses', 'insert') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'otps', 'update') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'personal_access_tokens', 'delete') as ok")->ok);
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

        // A queued job, run the way a worker runs it (sync queue, no request, no RLS context).
        config()->set('queue.default', 'sync');
        CountRowsJob::reset();
        foreach (self::API_TABLES as $table) {
            // Every queued job is itself recorded in job_statuses
            // (App\Listeners\RecordJobHistory): that table grows by one row
            // per dispatch, the row of the counting job included.
            $expected = $table === 'module_records' ? 2 : ($table === 'job_statuses' ? DB::table('job_statuses')->count() + 1 : 3);
            CountRowsJob::dispatch($table);
            $this->assertSame($expected, CountRowsJob::$counts[$table] ?? null, "{$table}: the job counts every row");
            $this->assertNull(CountRowsJob::$roles[$table], "{$table}: the job ran outside any RLS context");
        }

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
        $this->assertNull(DB::selectOne("select to_regprocedure('public.module_record_data_unchanged(bigint, jsonb)') as oid")->oid, 'the helper function is dropped');
        // Grants as before the migration: internal tables whole to both user roles, documents to none.
        $this->assertTrue(DB::selectOne("select has_table_privilege('anon', 'notifications', 'insert') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_table_privilege('authenticated', 'activity_log', 'delete') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_table_privilege('anon', 'job_statuses', 'update') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_table_privilege('authenticated', 'otps', 'insert') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_table_privilege('authenticated', 'personal_access_tokens', 'delete') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'documents', 'select') as ok")->ok);

        $migration->up();

        $this->assertSame(22, DB::table('pg_policies')->where('schemaname', 'public')->whereIn('tablename', self::API_TABLES)->count());
        $this->assertNotNull(DB::selectOne("select to_regprocedure('public.module_record_data_unchanged(bigint, jsonb)') as oid")->oid);
        $this->assertTrue(DB::selectOne("select has_function_privilege('authenticated', 'public.module_record_data_unchanged(bigint, jsonb)', 'execute') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_function_privilege('anon', 'public.module_record_data_unchanged(bigint, jsonb)', 'execute') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('anon', 'notifications', 'select') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'otps', 'insert') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'personal_access_tokens', 'delete') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_column_privilege('authenticated', 'personal_access_tokens', 'name', 'select') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_column_privilege('authenticated', 'personal_access_tokens', 'token', 'select') as ok")->ok, 'the hash of the token stays hidden');
        $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', 'module_records', 'update') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_column_privilege('authenticated', 'module_records', 'data', 'update') as ok")->ok);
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
            $rows['otps'][$user->id] = $id = (string) Str::uuid();
            DB::table('otps')->insert(['id' => $id, 'user_id' => $user->id, 'code' => 'hashed', 'ip_address' => '127.0.0.1', 'created_at' => $now, 'updated_at' => $now]);
            $rows['personal_access_tokens'][$user->id] = DB::table('personal_access_tokens')->insertGetId(['tokenable_type' => User::class, 'tokenable_id' => $user->id, 'name' => 'spa', 'token' => Str::random(64), 'abilities' => '["*"]', 'created_at' => $now, 'updated_at' => $now]);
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
