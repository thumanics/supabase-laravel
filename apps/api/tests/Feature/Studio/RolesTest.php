<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Studio > Database > Roles: an administrator reads the roles; changing
 * them needs the switch and a recent authentication, never touches a
 * superuser, a system role or the role of the application, and never
 * writes a password to the log.
 */
class RolesTest extends DatabaseObjectsTestCase
{
    protected function switch(): string
    {
        return 'roles';
    }

    protected function url(): string
    {
        return '/api/studio/roles';
    }

    public function test_an_administrator_lists_the_roles_and_the_system_ones_are_hidden(): void
    {
        $this->signIn();

        $roles = collect($this->req('GET')->assertOk()->assertJsonPath('meta.writable', false)->json('data'))->keyBy('name');

        $this->assertTrue($roles->has('postgres'));
        $this->assertFalse($roles->keys()->contains(fn (string $name): bool => str_starts_with($name, 'pg_')));
        $this->assertSame('superuser', $roles['postgres']['protected_reason']);
        $this->assertSame(['name', 'login', 'superuser', 'createrole', 'createdb', 'bypassrls', 'inherit', 'connection_limit', 'valid_until', 'member_of', 'system', 'current', 'protected_reason'], array_keys($roles['postgres']));

        $all = collect($this->req('GET', '?system=1')->assertOk()->json('data'))->keyBy('name');
        $this->assertTrue($all['pg_monitor']['system']);
        $this->assertSame('system', $all['pg_monitor']['protected_reason']);
    }

    public function test_nothing_is_changed_while_the_switch_is_off(): void
    {
        $this->signIn();

        $this->req('POST', '', ['name' => 'studio_probe'])->assertForbidden();
        $this->req('PATCH', '/studio_probe', ['login' => true])->assertForbidden();
        $this->req('DELETE', '/studio_probe')->assertForbidden();
        $this->assertFalse($this->exists('studio_probe'));
    }

    public function test_a_role_is_created_altered_and_dropped_without_its_password_in_the_log(): void
    {
        $admin = $this->signIn(true);

        $this->req('POST', '', ['name' => 'studio_probe', 'login' => true, 'connection_limit' => 3, 'password' => "pa'ss word-123", 'valid_until' => '2099-01-01T00:00:00Z'])->assertCreated();

        $role = collect($this->req('GET')->json('data'))->firstWhere('name', 'studio_probe');
        $this->assertTrue($role['login']);
        $this->assertFalse($role['superuser']);
        $this->assertFalse($role['bypassrls']);
        $this->assertSame(3, $role['connection_limit']);
        $this->assertStringStartsWith('2099-01-01', $role['valid_until']);
        $this->assertNull($role['protected_reason']);

        $this->req('POST', '', ['name' => 'studio_probe'])->assertStatus(422);

        $this->req('PATCH', '/studio_probe', ['login' => false, 'createdb' => true, 'connection_limit' => -1, 'valid_until' => null])->assertOk();
        $role = collect($this->req('GET')->json('data'))->firstWhere('name', 'studio_probe');
        $this->assertFalse($role['login']);
        $this->assertTrue($role['createdb']);
        $this->assertNull($role['valid_until']);

        $this->req('DELETE', '/studio_probe')->assertOk();
        $this->assertFalse($this->exists('studio_probe'));

        $this->assertDatabaseHas('activity_log', ['log_name' => 'studio', 'event' => 'role.created', 'causer_id' => $admin->id]);
        $this->assertStringNotContainsString('word-123', (string) Activity::query()->where('event', 'role.created')->value('properties'));
    }

    public function test_a_superuser_a_system_role_and_the_application_role_are_never_touched(): void
    {
        $this->signIn(true);
        $application = (string) DB::connection()->getConfig('username');

        foreach (array_unique(['postgres', 'pg_monitor', 'authenticated', $application]) as $name) {
            $this->req('PATCH', '/'.$name, ['login' => false])->assertForbidden();
            $this->req('DELETE', '/'.$name)->assertForbidden();
        }

        $this->req('DELETE', '/no_such_role')->assertNotFound();
        $this->assertTrue($this->exists($application));
    }

    public function test_a_role_is_never_created_superuser_nor_with_a_bad_name(): void
    {
        $this->signIn(true);

        $this->req('POST', '', ['name' => 'studio_probe', 'superuser' => true, 'bypassrls' => true])->assertCreated();
        $role = collect($this->req('GET')->json('data'))->firstWhere('name', 'studio_probe');
        $this->assertFalse($role['superuser']);
        $this->assertFalse($role['bypassrls']);

        foreach (['pg_probe', 'Probe', 'a"; drop role x; --', '', 'x y'] as $name) {
            $this->req('POST', '', ['name' => $name])->assertStatus(422);
        }
        $this->req('PATCH', '/studio_probe', [])->assertStatus(422);
        $this->req('POST', '', ['name' => 'studio_short', 'password' => 'abc'])->assertStatus(422);
    }

    public function test_a_member_is_refused_and_a_change_needs_a_recent_authentication(): void
    {
        $this->signIn(true, 'user');
        $this->req('GET')->assertForbidden();

        $this->signIn(true);
        $this->travel(10)->minutes();
        $this->req('GET')->assertOk();
        $this->req('POST', '', ['name' => 'studio_probe'])->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->assertFalse($this->exists('studio_probe'));

        $this->send($this->device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->req('POST', '', ['name' => 'studio_probe'])->assertCreated();
    }

    private function exists(string $name): bool
    {
        return DB::selectOne('select 1 as found from pg_roles where rolname = ?', [$name]) !== null;
    }
}
