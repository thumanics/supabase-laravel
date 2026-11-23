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
 * Studio > Row policies: an administrator reads the row level security of
 * the tables; changing it needs the switch, runs one statement and is logged.
 */
class PolicyEditorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement('create table if not exists policy_probe (id bigserial primary key, owner_id bigint, note text)');
    }

    public function test_an_administrator_lists_the_tables_and_their_policies(): void
    {
        $this->signIn('admin');

        $response = $this->getJson('/api/studio/policies')->assertOk()->assertJsonPath('meta.writable', false);
        $tables = collect($response->json('data'))->keyBy('table');

        $this->assertTrue($tables->has('policy_probe'));
        $this->assertFalse($tables['policy_probe']['rls']);
        $this->assertSame([], $tables['policy_probe']['policies']);
        $this->assertSame(['id', 'owner_id', 'note'], array_column($tables['policy_probe']['columns'], 'name'));
        $this->assertContains('authenticated', $response->json('meta.roles'));
    }

    public function test_nothing_is_changed_while_the_switch_is_off(): void
    {
        $this->signIn('admin');

        $this->postJson('/api/studio/policies', $this->policy())->assertForbidden();
        $this->putJson('/api/studio/policies/policy_probe/rls', ['enabled' => true])->assertForbidden();
        $this->deleteJson('/api/studio/policies/policy_probe/probe_owner_reads')->assertForbidden();
    }

    public function test_an_administrator_creates_and_drops_a_policy_and_switches_rls(): void
    {
        $admin = $this->signIn('admin');
        config(['studio.policies.allow_writes' => true]);

        $this->putJson('/api/studio/policies/policy_probe/rls', ['enabled' => true])->assertOk();
        $this->postJson('/api/studio/policies', $this->policy())->assertCreated();

        $probe = collect($this->getJson('/api/studio/policies')->json('data'))->firstWhere('table', 'policy_probe');
        $this->assertTrue($probe['rls']);
        $this->assertSame('probe_owner_reads', $probe['policies'][0]['name']);
        $this->assertSame('select', $probe['policies'][0]['command']);
        $this->assertSame(['authenticated'], $probe['policies'][0]['roles']);
        $this->assertStringContainsString('owner_id', $probe['policies'][0]['using']);

        // The same name again is refused by PostgreSQL, and said so.
        $this->postJson('/api/studio/policies', $this->policy())->assertStatus(422);

        $this->deleteJson('/api/studio/policies/policy_probe/probe_owner_reads')->assertOk();
        $this->putJson('/api/studio/policies/policy_probe/rls', ['enabled' => false])->assertOk();

        $probe = collect($this->getJson('/api/studio/policies')->json('data'))->firstWhere('table', 'policy_probe');
        $this->assertFalse($probe['rls']);
        $this->assertSame([], $probe['policies']);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'studio', 'event' => 'policy.created', 'causer_id' => $admin->id]);
    }

    public function test_an_expression_cannot_carry_a_second_statement_or_an_unknown_target(): void
    {
        $this->signIn('admin');
        config(['studio.policies.allow_writes' => true]);

        foreach (['true); drop table users; --', 'true) with check (true', 'owner_id = 1 /* x */', 'owner_id = 1 -- x'] as $expression) {
            $this->postJson('/api/studio/policies', $this->policy(['using' => $expression]))->assertStatus(422);
        }

        // A parenthesis inside a literal balances nothing, however it is quoted.
        foreach ([
            "'(' = 'x') with check (true or 'y' = ')'",
            '"(" = 1) with check (true or 1 = ")"',
            '$a$($a$ = note) with check (true or note = $a$)$a$',
            "'$$' = '(') with check (true or ')' = '$$'",
            "note = E'\\'' ) with check (true or '' = E'\\''",
            '$é$($é$ = note) with check (true or note = $é$)$é$',
            'é$$ = note) with check (true or note = é$$',
            "note = 'never closed",
        ] as $expression) {
            $this->postJson('/api/studio/policies', $this->policy(['using' => $expression]))->assertStatus(422)->assertJsonValidationErrors('using');
        }

        $this->assertSame(0, DB::table('pg_policies')->where('tablename', 'policy_probe')->count());

        // Parentheses that close before the end, or sit in a literal, are fine.
        $this->postJson('/api/studio/policies', $this->policy(['using' => "(select auth.uid()) = owner_id and (note <> ')' or note = \$a\$(\$a\$)"]))->assertCreated();
        $this->deleteJson('/api/studio/policies/policy_probe/probe_owner_reads')->assertOk();

        $this->postJson('/api/studio/policies', $this->policy(['table' => 'no_such_table']))->assertNotFound();
        $this->postJson('/api/studio/policies', $this->policy(['table' => 'users; drop table users']))->assertStatus(422);
        $this->postJson('/api/studio/policies', $this->policy(['roles' => ['postgres']]))->assertStatus(422);
        $this->postJson('/api/studio/policies', $this->policy(['command' => 'select', 'check' => 'true']))->assertStatus(422);

        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_a_member_and_a_guest_are_refused(): void
    {
        $this->getJson('/api/studio/policies')->assertUnauthorized();

        $this->signIn('user');
        $this->getJson('/api/studio/policies')->assertForbidden();
        $this->postJson('/api/studio/policies', $this->policy())->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function policy(array $overrides = []): array
    {
        return $overrides + [
            'table' => 'policy_probe',
            'name' => 'probe_owner_reads',
            'command' => 'select',
            'roles' => ['authenticated'],
            'using' => 'owner_id = (select auth.uid())',
        ];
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
