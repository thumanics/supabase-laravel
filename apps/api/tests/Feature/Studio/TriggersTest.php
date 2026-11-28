<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use Illuminate\Support\Facades\DB;

/**
 * Studio > Database > Triggers: an administrator reads the triggers of the
 * tables that are not the platform's; enabling, disabling, creating and
 * dropping one need the switch and a recent authentication, and only take
 * a table and a trigger function the catalogs show.
 */
class TriggersTest extends DatabaseObjectsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        DB::statement('create table studio_trigger_probe (id bigserial primary key, note text, touched boolean default false)');
        DB::statement('create function public.studio_trigger_touch() returns trigger language plpgsql as $$ begin new.touched := true; return new; end $$');
        DB::statement('create function public.studio_trigger_args(x integer) returns integer language sql as $$ select x $$');
        DB::statement('create trigger studio_probe_touch before insert or update on public.studio_trigger_probe for each row execute function public.studio_trigger_touch()');
    }

    protected function switch(): string
    {
        return 'triggers';
    }

    protected function url(): string
    {
        return '/api/studio/triggers';
    }

    public function test_an_administrator_lists_the_triggers_the_tables_and_the_functions_to_pick(): void
    {
        $this->signIn();

        $response = $this->req('GET')->assertOk()->assertJsonPath('meta.writable', false);
        $trigger = collect($response->json('data'))->firstWhere('name', 'studio_probe_touch');

        $this->assertSame(['public', 'studio_trigger_probe', 'before', ['insert', 'update'], 'row', 'public.studio_trigger_touch', true, 'enabled'], [
            $trigger['schema'], $trigger['table'], $trigger['timing'], $trigger['events'], $trigger['orientation'], $trigger['function'], $trigger['enabled'], $trigger['state'],
        ]);
        $this->assertStringContainsString('studio_trigger_touch', $trigger['definition']);
        $this->assertContains(['schema' => 'public', 'table' => 'studio_trigger_probe'], $response->json('meta.tables'));
        $this->assertContains(['schema' => 'public', 'name' => 'studio_trigger_touch'], $response->json('meta.functions'));
        $this->assertNotContains(['schema' => 'public', 'name' => 'studio_trigger_args'], $response->json('meta.functions'));
    }

    public function test_nothing_is_changed_while_the_switch_is_off(): void
    {
        $this->signIn();
        $id = $this->idOf('studio_probe_touch');

        $this->req('PUT', "/{$id}/enabled", ['enabled' => false])->assertForbidden();
        $this->req('DELETE', "/{$id}")->assertForbidden();
        $this->req('POST', '', $this->payload())->assertForbidden();
        $this->assertSame('O', $this->state('studio_probe_touch'));
    }

    public function test_a_trigger_is_disabled_enabled_and_dropped(): void
    {
        $admin = $this->signIn(true);
        $id = $this->idOf('studio_probe_touch');

        $this->req('PUT', "/{$id}/enabled", ['enabled' => false])->assertOk();
        $this->assertSame('D', $this->state('studio_probe_touch'));
        $this->assertFalse(collect($this->req('GET')->json('data'))->firstWhere('id', $id)['enabled']);

        $this->req('PUT', "/{$id}/enabled", ['enabled' => true])->assertOk();
        $this->assertSame('O', $this->state('studio_probe_touch'));

        $this->req('DELETE', "/{$id}")->assertOk();
        $this->assertNull($this->state('studio_probe_touch'));
        $this->req('DELETE', "/{$id}")->assertNotFound();
        $this->assertDatabaseHas('activity_log', ['log_name' => 'studio', 'event' => 'trigger.dropped', 'causer_id' => $admin->id]);
    }

    public function test_a_trigger_is_created_from_a_table_events_timing_and_function(): void
    {
        $this->signIn(true);

        $this->req('POST', '', $this->payload())->assertCreated();

        $trigger = collect($this->req('GET')->json('data'))->firstWhere('name', 'studio_probe_after');
        $this->assertSame(['after', ['insert', 'delete'], 'row'], [$trigger['timing'], $trigger['events'], $trigger['orientation']]);

        $this->req('POST', '', $this->payload())->assertStatus(422);
        $this->req('POST', '', $this->payload(['name' => 'studio_probe_trunc', 'events' => ['truncate']]))->assertCreated();
        $this->assertSame('statement', collect($this->req('GET')->json('data'))->firstWhere('name', 'studio_probe_trunc')['orientation']);
    }

    public function test_an_unknown_table_function_or_value_is_refused(): void
    {
        $this->signIn(true);

        $this->req('POST', '', $this->payload(['table' => 'no_such_table']))->assertNotFound();
        $this->req('POST', '', $this->payload(['schema' => 'auth', 'table' => 'users']))->assertNotFound();
        $this->req('POST', '', $this->payload(['function' => 'studio_trigger_args']))->assertNotFound();
        $this->req('POST', '', $this->payload(['function' => 'now']))->assertNotFound();
        $this->req('POST', '', $this->payload(['timing' => 'during']))->assertStatus(422);
        $this->req('POST', '', $this->payload(['events' => []]))->assertStatus(422);
        $this->req('POST', '', $this->payload(['events' => ['insert', 'x']]))->assertStatus(422);
        $this->req('POST', '', $this->payload(['name' => 'a"; drop table users; --']))->assertStatus(422);
        $this->req('PUT', '/'.$this->idOf('studio_probe_touch').'/enabled', [])->assertStatus(422);
        $this->req('PUT', '/999999999/enabled', ['enabled' => true])->assertNotFound();
        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_a_member_is_refused_and_a_change_needs_a_recent_authentication(): void
    {
        $this->signIn(true, 'user');
        $this->req('GET')->assertForbidden();

        $this->signIn(true);
        $id = $this->idOf('studio_probe_touch');
        $this->travel(10)->minutes();
        $this->req('GET')->assertOk();
        $this->req('PUT', "/{$id}/enabled", ['enabled' => false])->assertStatus(403)->assertJsonPath('reauthentication_required', true);

        $this->send($this->device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->req('PUT', "/{$id}/enabled", ['enabled' => false])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function payload(array $override = []): array
    {
        return $override + [
            'schema' => 'public',
            'table' => 'studio_trigger_probe',
            'name' => 'studio_probe_after',
            'timing' => 'after',
            'events' => ['insert', 'delete'],
            'function_schema' => 'public',
            'function' => 'studio_trigger_touch',
        ];
    }

    private function idOf(string $name): int
    {
        return (int) DB::scalar('select oid::bigint from pg_trigger where tgname = ?', [$name]);
    }

    private function state(string $name): ?string
    {
        $value = DB::scalar('select tgenabled from pg_trigger where tgname = ?', [$name]);

        return $value === null ? null : (string) $value;
    }
}
