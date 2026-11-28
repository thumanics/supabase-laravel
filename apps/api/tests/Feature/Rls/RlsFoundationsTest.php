<?php

namespace Tests\Feature\Rls;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Rls\Claims\DefaultClaimsProvider;
use SupabaseLaravel\Rls\Contracts\ClaimsProvider;
use SupabaseLaravel\Rls\Exceptions\InvalidRoleException;
use SupabaseLaravel\Rls\Exceptions\UnsupportedDriverException;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\RlsManager;
use Tests\Feature\Rls\Support\InteractsWithRlsNotes;
use Tests\Feature\Rls\Support\RlsNote;
use Tests\TestCase;

/**
 * Package migration (roles, auth.* functions, grants), claims provider and the
 * Rls::as*() helpers used by jobs and tests.
 */
class RlsFoundationsTest extends TestCase
{
    use InteractsWithRlsNotes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createNotesTable();
    }

    protected function tearDown(): void
    {
        DefaultClaimsProvider::flushExtensions();

        parent::tearDown();
    }

    public function test_migration_creates_roles_schema_functions_and_membership(): void
    {
        $roles = collect(DB::select("select rolname, rolcanlogin, rolbypassrls from pg_roles where rolname in ('anon', 'authenticated', 'service_role')"))
            ->keyBy('rolname');

        $this->assertCount(3, $roles);
        $this->assertFalse($roles['anon']->rolcanlogin);
        $this->assertFalse($roles['authenticated']->rolcanlogin);
        $this->assertTrue($roles['service_role']->rolbypassrls, 'service_role must bypass RLS');

        $this->assertTrue(DB::selectOne("select pg_has_role(current_user, 'authenticated', 'member') as ok")->ok);
        $this->assertTrue(DB::selectOne("select pg_has_role(current_user, 'service_role', 'member') as ok")->ok);

        $functions = collect(DB::select("select proname from pg_proc where pronamespace = 'auth'::regnamespace"))->pluck('proname');
        foreach (['uid', 'jwt', 'role', 'email', 'aal', 'session_id', 'has_permission', 'has_role'] as $function) {
            $this->assertContains($function, $functions);
        }

        $this->assertSame('bigint', DB::selectOne("select pg_get_function_result('auth.uid'::regproc) as type")->type);
    }

    public function test_internal_tables_are_granted_and_others_denied_by_default(): void
    {
        $grants = collect(DB::select(<<<'SQL'
            select grantee, table_name, privilege_type
            from information_schema.role_table_grants
            where grantee in ('anon', 'authenticated') and table_schema = 'public'
            SQL));

        $this->assertTrue($grants->contains(fn ($g) => $g->grantee === 'authenticated' && $g->table_name === 'sessions' && $g->privilege_type === 'UPDATE'));
        // personal_access_tokens and otps left the internal grants: the owner reads, nobody writes under the user roles.
        // The hash of a token is a secret column (rls.grants.secret_columns): SELECT on the other columns only.
        $this->assertTrue($grants->contains(fn ($g) => $g->grantee === 'authenticated' && $g->table_name === 'otps' && $g->privilege_type === 'SELECT'), 'otps');
        $this->assertTrue((bool) DB::selectOne("select has_column_privilege('authenticated', 'personal_access_tokens', 'name', 'SELECT') as ok")->ok);
        $this->assertFalse((bool) DB::selectOne("select has_column_privilege('authenticated', 'personal_access_tokens', 'token', 'SELECT') as ok")->ok);
        foreach (['personal_access_tokens', 'otps'] as $table) {
            $this->assertFalse($grants->contains(fn ($g) => $g->grantee === 'authenticated' && $g->table_name === $table && $g->privilege_type !== 'SELECT'), "{$table}: select only");
            $this->assertFalse($grants->contains(fn ($g) => $g->grantee === 'anon' && $g->table_name === $table), "{$table}: nothing for anon");
        }
        $this->assertTrue($grants->contains(fn ($g) => $g->grantee === 'authenticated' && $g->table_name === 'permissions' && $g->privilege_type === 'SELECT'));
        $this->assertTrue($grants->contains(fn ($g) => $g->grantee === 'anon' && $g->table_name === 'settings' && $g->privilege_type === 'SELECT'));
        $this->assertFalse($grants->contains(fn ($g) => $g->grantee === 'anon' && $g->table_name === 'settings' && $g->privilege_type === 'INSERT'));
        // roles and permissions carry RLS policies for authenticated only: no
        // anon grant, so an anonymous request can never cache an empty spatie set.
        foreach (['roles', 'permissions'] as $table) {
            $this->assertFalse($grants->contains(fn ($g) => $g->grantee === 'anon' && $g->table_name === $table), "anon must have no privilege on {$table}");
        }
        $exposed = config('rls.grants.exposed');
        $this->assertSame(
            in_array('users', $exposed, true) || array_key_exists('users', $exposed),
            $grants->contains(fn ($g) => $g->table_name === 'users'),
            'users is granted only when the app exposes it',
        );
        $this->assertFalse($grants->contains(fn ($g) => $g->table_name === 'employees'));

        $this->assertTrue(DB::selectOne("select has_table_privilege('service_role', 'employees', 'select') as ok")->ok);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/permission denied for table employees/');
        Rls::asAnonymous(fn () => DB::table('employees')->count());
    }

    public function test_auth_functions_read_the_transaction_local_claims(): void
    {
        $this->assertNull(DB::selectOne('select auth.uid() as uid')->uid);
        $this->assertNull(DB::selectOne('select auth.role() as role')->role);
        $this->assertNull(DB::selectOne('select auth.jwt() as jwt')->jwt);
        $this->assertFalse(DB::selectOne("select auth.has_permission('x') as ok")->ok);

        $row = Rls::as('authenticated', [
            'sub' => '42',
            'email' => 'a@example.test',
            'aal' => 'aal2',
            'session_id' => 'sess-1',
            'app_metadata' => ['roles' => ['admin'], 'permissions' => ['notes.read']],
        ], fn () => DB::selectOne(<<<'SQL'
            select auth.uid() as uid, auth.role() as role, auth.email() as email, auth.aal() as aal,
                   auth.session_id() as session_id, auth.has_permission('notes.read') as can_read,
                   auth.has_permission('notes.write') as can_write, auth.has_role('admin') as is_admin,
                   auth.jwt() ->> 'sub' as sub, current_user as pg_user
            SQL));

        $this->assertSame(42, (int) $row->uid);
        $this->assertSame('authenticated', $row->role);
        $this->assertSame('authenticated', $row->pg_user);
        $this->assertSame('a@example.test', $row->email);
        $this->assertSame('aal2', $row->aal);
        $this->assertSame('sess-1', $row->session_id);
        $this->assertTrue($row->can_read);
        $this->assertFalse($row->can_write);
        $this->assertTrue($row->is_admin);
        $this->assertSame('42', $row->sub);

        // A non-numeric sub never breaks the query: auth.uid() is simply null.
        $uid = Rls::as('authenticated', ['sub' => 'not-a-number'], fn () => DB::selectOne('select auth.uid() as uid')->uid);
        $this->assertNull($uid);

        // Legacy pgTAP-style GUCs are honoured too.
        $uid = DB::transaction(function () {
            DB::unprepared("set local request.jwt.claim.sub = '7'");

            return DB::selectOne('select auth.uid() as uid')->uid;
        });
        $this->assertSame(7, (int) $uid);
    }

    public function test_context_is_reset_after_the_callback_even_inside_an_outer_transaction(): void
    {
        // RefreshDatabase already holds a transaction, so this is the savepoint path.
        Rls::as('authenticated', ['sub' => '1'], fn () => null);

        $row = DB::selectOne("select current_user as pg_user, auth.uid() as uid, current_setting('request.jwt.claims', true) as claims");

        $this->assertSame('postgres', $row->pg_user);
        $this->assertNull($row->uid);
        $this->assertSame('', (string) $row->claims);
        $this->assertFalse(Rls::active());
    }

    public function test_context_is_reset_after_an_exception(): void
    {
        try {
            Rls::as('authenticated', ['sub' => '1'], function () {
                throw new \RuntimeException('boom');
            });
            $this->fail('exception expected');
        } catch (\RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $this->assertSame('postgres', DB::selectOne('select current_user as pg_user')->pg_user);
        $this->assertNull(Rls::current());
        $this->assertSame(1, DB::transactionLevel(), 'only the test transaction remains');
    }

    public function test_nested_contexts_restore_the_outer_one(): void
    {
        $seen = Rls::as('service_role', ['sub' => null], function () {
            $inner = Rls::as('authenticated', ['sub' => '5'], fn () => DB::selectOne('select current_user as u, auth.uid() as uid'));
            $outer = DB::selectOne('select current_user as u, auth.uid() as uid');

            return [$inner, $outer, Rls::role()];
        });

        $this->assertSame(['authenticated', 5], [$seen[0]->u, (int) $seen[0]->uid]);
        $this->assertSame(['service_role', null], [$seen[1]->u, $seen[1]->uid]);
        $this->assertSame('service_role', $seen[2]);
        $this->assertNull(Rls::role());
    }

    public function test_only_configured_roles_are_accepted(): void
    {
        $this->expectException(InvalidRoleException::class);

        Rls::as('postgres', [], fn () => null);
    }

    public function test_as_user_as_anonymous_and_as_service_apply_rls(): void
    {
        $a = $this->makeUser();
        $b = $this->makeUser();
        $this->note($a, 'a1');
        $this->note($a, 'a2');
        $this->note($b, 'b1', public: true);

        $this->assertSame(['a1', 'a2'], Rls::asUser($a, fn () => RlsNote::orderBy('id')->pluck('title')->all()));
        $this->assertSame(['b1'], Rls::asUser($b, fn () => RlsNote::pluck('title')->all()));
        $this->assertSame([], Rls::asAnonymous(fn () => RlsNote::pluck('title')->all()), 'anon has no policy, sees nothing');
        $this->assertSame(['a1', 'a2', 'b1'], Rls::asService(fn () => RlsNote::orderBy('id')->pluck('title')->all()));

        Rls::policy('rls_notes')->for('select')->to('anon')->using('is_public')->create();
        $this->assertSame(['b1'], Rls::asAnonymous(fn () => RlsNote::pluck('title')->all()));

        // Writing another user's row is refused by WITH CHECK, and the transaction is rolled back.
        try {
            Rls::asUser($a, fn () => RlsNote::create(['user_id' => $b->id, 'title' => 'forged']));
            $this->fail('WITH CHECK violation expected');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('row-level security policy', $exception->getMessage());
        }

        $this->assertCount(3, $this->allNoteIds());
    }

    public function test_default_claims_provider_publishes_spatie_permissions_and_auth_attributes(): void
    {
        $user = $this->makeUser();
        $this->grantReadAll($user);

        $request = Request::create('/x');
        $request->attributes->set('auth.session_id', 'sess-42');
        $request->attributes->set('auth.aal', 'aal2');

        DefaultClaimsProvider::extend(fn (array $claims) => $claims + ['tenant_id' => 'acme']);

        $claims = app(ClaimsProvider::class)->forUser($user, $request);

        $this->assertSame((string) $user->id, $claims['sub']);
        $this->assertSame('authenticated', $claims['role']);
        $this->assertSame($user->email, $claims['email']);
        $this->assertSame('sess-42', $claims['session_id']);
        $this->assertSame('aal2', $claims['aal']);
        $this->assertSame([self::READ_ALL_PERMISSION], $claims['app_metadata']['permissions']);
        $this->assertSame([], $claims['app_metadata']['roles']);
        $this->assertSame('acme', $claims['tenant_id']);

        $anon = app(ClaimsProvider::class)->forAnonymous();
        $this->assertSame('anon', $anon['role']);
        $this->assertArrayNotHasKey('sub', $anon);

        $service = app(ClaimsProvider::class)->forService();
        $this->assertSame('service_role', $service['role']);
    }

    public function test_has_permission_in_a_policy_follows_spatie(): void
    {
        $a = $this->makeUser();
        $auditor = $this->makeUser();
        $this->note($a, 'secret');

        $this->assertSame([], Rls::asUser($auditor, fn () => RlsNote::pluck('title')->all()));

        $this->grantReadAll($auditor);

        $this->assertSame(['secret'], Rls::asUser($auditor, fn () => RlsNote::pluck('title')->all()));
        $this->assertSame(0, Rls::asUser($auditor, fn () => RlsNote::where('title', 'secret')->update(['title' => 'x'])), 'read-all is read only');
    }

    public function test_helpers_are_a_no_op_on_non_postgres_connections(): void
    {
        config()->set('database.connections.rls_sqlite', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        config()->set('rls.connection', 'rls_sqlite');
        $this->app->forgetInstance(RlsManager::class);

        $ran = Rls::asService(fn () => 'ran');

        $this->assertSame('ran', $ran);
        $this->assertSame(0, DB::connection('rls_sqlite')->transactionLevel());

        config()->set('rls.non_pgsql', 'fail');
        $this->expectException(UnsupportedDriverException::class);
        Rls::asService(fn () => 'ran');
    }
}
