<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Http\Controllers\Studio\SqlController;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Studio > SQL, read mode, runs as `supabase_read_only_user` (migration
 * create_supabase_read_only_user_role): NOLOGIN, BYPASSRLS, member of
 * pg_read_all_data only. The read-only transaction and the role guard each
 * other: a write fails on privileges even in a read write transaction.
 */
class SqlReadOnlyRoleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $usable = DB::selectOne(<<<'SQL'
            select exists (
                select 1 from pg_roles r
                where r.rolname = ? and r.rolbypassrls and pg_has_role(r.oid, 'pg_read_all_data', 'USAGE') and pg_has_role(current_user, r.oid, 'MEMBER')
            ) as usable
            SQL, [SqlController::READ_ONLY_ROLE])->usable;

        if (! $usable) {
            $this->markTestSkipped('supabase_read_only_user is not usable by the role of the tests (the migration needs a superuser).');
        }

        Role::findOrCreate('admin', 'api');
        $this->admin = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $this->admin->assignRole('admin');
        Sanctum::actingAs($this->admin);
    }

    public function test_the_role_is_nologin_read_only_and_reads_through_pg_read_all_data(): void
    {
        $role = DB::selectOne('select rolcanlogin, rolbypassrls, rolsuper, rolconfig from pg_roles where rolname = ?', [SqlController::READ_ONLY_ROLE]);

        $this->assertFalse($role->rolcanlogin);
        $this->assertTrue($role->rolbypassrls);
        $this->assertFalse($role->rolsuper);
        $this->assertStringContainsString('default_transaction_read_only=on', (string) $role->rolconfig);
    }

    public function test_a_read_runs_as_the_read_only_role_and_sees_every_row(): void
    {
        $this->postJson('/api/studio/sql', ['query' => 'select current_user as who'])
            ->assertOk()
            ->assertJsonPath('data.rows.0.0', SqlController::READ_ONLY_ROLE);

        // users has RLS (no policy for this role): BYPASSRLS keeps every row visible.
        $this->postJson('/api/studio/sql', ['query' => "select email from users where id = {$this->admin->id}"])
            ->assertOk()
            ->assertJsonPath('data.rows.0.0', $this->admin->email);
    }

    public function test_a_write_fails_in_read_mode_whatever_the_statement_tries(): void
    {
        $update = "update users set first_name = 'x' where id = {$this->admin->id}";

        foreach ([
            $update,
            'set transaction read write',
            "do \$\$ begin set transaction read write; {$update}; end \$\$",
            "do \$\$ begin reset role; {$update}; end \$\$",
        ] as $sql) {
            $this->postJson('/api/studio/sql', ['query' => $sql])->assertStatus(422);
        }

        $this->assertNotSame('x', $this->admin->fresh()->first_name);
        $this->assertSame(1, DB::table('users')->where('id', $this->admin->id)->update(['first_name' => 'still writable']));
    }

    public function test_the_role_refuses_a_write_even_in_a_read_write_transaction(): void
    {
        DB::beginTransaction();

        try {
            DB::statement('set local role '.SqlController::READ_ONLY_ROLE);
            DB::statement('set transaction read write');

            $this->assertSame(SqlController::READ_ONLY_ROLE, DB::selectOne('select current_user as u')->u);
            $this->assertSame('off', DB::selectOne("select current_setting('transaction_read_only') as v")->v);
            $this->assertSame(1, (int) DB::selectOne('select count(*) as n from users where id = ?', [$this->admin->id])->n);

            DB::statement("update users set first_name = 'x' where id = ?", [$this->admin->id]);
            $this->fail('The read-only role wrote a row.');
        } catch (QueryException $exception) {
            $this->assertSame('42501', $exception->getCode());
        } finally {
            DB::rollBack();
        }

        $this->assertNotSame('x', $this->admin->fresh()->first_name);
    }

    public function test_write_mode_keeps_the_connection_role(): void
    {
        config(['studio.sql.allow_writes' => true]);

        $this->postJson('/api/studio/sql', ['query' => "update users set first_name = 'Renamed' where id = {$this->admin->id}", 'write' => true])
            ->assertOk()
            ->assertJsonPath('data.affected', 1);

        $this->assertSame('Renamed', $this->admin->fresh()->first_name);
    }
}
