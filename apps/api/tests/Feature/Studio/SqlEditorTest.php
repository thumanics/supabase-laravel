<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Studio > SQL (POST /api/studio/sql): administrators only, read only
 * unless writes are switched on, one statement, masked secrets, audited.
 */
class SqlEditorTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_administrator_reads_with_a_query(): void
    {
        $admin = $this->signIn('admin');

        $this->postJson('/api/studio/sql', ['query' => "select id, email, password from users where id = {$admin->id};"])
            ->assertOk()
            ->assertJsonPath('data.columns', ['id', 'email', 'password'])
            ->assertJsonPath('data.rows.0.1', $admin->email)
            ->assertJsonPath('data.rows.0.2', '••••••')
            ->assertJsonPath('data.read_only', true)
            ->assertJsonPath('data.row_count', 1);

        $this->assertDatabaseHas('activity_log', ['log_name' => 'studio', 'event' => 'sql.read', 'causer_id' => $admin->id]);
    }

    public function test_the_rows_sent_back_are_capped(): void
    {
        $this->signIn('admin');
        config(['studio.sql.max_rows' => 3]);

        $this->postJson('/api/studio/sql', ['query' => 'select generate_series(1, 10) as n'])
            ->assertOk()
            ->assertJsonPath('data.row_count', 3)
            ->assertJsonPath('data.truncated', true);
    }

    public function test_a_read_cannot_write_and_runs_one_statement(): void
    {
        $admin = $this->signIn('admin');

        $this->postJson('/api/studio/sql', ['query' => "update users set first_name = 'x' where id = {$admin->id}"])->assertStatus(422);
        $this->postJson('/api/studio/sql', ['query' => 'select 1; select 2'])->assertStatus(422);
        $this->postJson('/api/studio/sql', ['query' => 'select * from no_such_table'])->assertStatus(422);

        $this->assertNotSame('x', $admin->fresh()->first_name);
        // The refused update did not leave the connection read only.
        $this->assertSame(1, DB::table('users')->where('id', $admin->id)->update(['first_name' => 'still writable']));
    }

    public function test_writes_are_refused_unless_switched_on(): void
    {
        $admin = $this->signIn('admin');
        $update = ['query' => "update users set first_name = 'Renamed' where id = {$admin->id}", 'write' => true];

        $this->postJson('/api/studio/sql', $update)->assertForbidden();
        $this->assertNotSame('Renamed', $admin->fresh()->first_name);

        config(['studio.sql.allow_writes' => true]);

        $this->postJson('/api/studio/sql', $update)->assertOk()->assertJsonPath('data.affected', 1)->assertJsonPath('data.read_only', false);
        $this->assertSame('Renamed', $admin->fresh()->first_name);
    }

    public function test_a_member_and_a_guest_are_refused(): void
    {
        $this->postJson('/api/studio/sql', ['query' => 'select 1'])->assertUnauthorized();

        $this->signIn('user');
        $this->postJson('/api/studio/sql', ['query' => 'select 1'])->assertForbidden();
    }

    private function signIn(string $role): User
    {
        Role::findOrCreate($role, 'api');
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
