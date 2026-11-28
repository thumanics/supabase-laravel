<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use Illuminate\Support\Facades\DB;

/**
 * Studio > Database > Functions: an administrator reads the functions of
 * the schemas that are not the platform's, with their definition; creating
 * and dropping one needs the switch and a recent authentication, and the
 * text must be one CREATE FUNCTION or PROCEDURE statement.
 */
class FunctionsTest extends DatabaseObjectsTestCase
{
    private const CREATE = 'create or replace function public.studio_probe_add(a integer, b integer default 1) returns integer language sql immutable as $$ select a + b; $$;';

    protected function switch(): string
    {
        return 'functions';
    }

    protected function url(): string
    {
        return '/api/studio/functions';
    }

    public function test_an_administrator_lists_the_functions_and_reads_a_definition(): void
    {
        $this->signIn();
        DB::statement('create function public.studio_probe_sec() returns text language plpgsql security definer stable as $$ begin return \'x\'; end $$');
        DB::statement('create procedure public.studio_probe_proc(x integer) language sql as $$ select x $$');

        $response = $this->req('GET')->assertOk()->assertJsonPath('meta.writable', false);
        $functions = collect($response->json('data'))->keyBy('name');

        $this->assertSame(['public', 'text', 'plpgsql', true, 'stable', 'function'], [
            $functions['studio_probe_sec']['schema'], $functions['studio_probe_sec']['return_type'], $functions['studio_probe_sec']['language'],
            $functions['studio_probe_sec']['security_definer'], $functions['studio_probe_sec']['volatility'], $functions['studio_probe_sec']['kind'],
        ]);
        $this->assertSame('procedure', $functions['studio_probe_proc']['kind']);
        $this->assertSame('IN x integer', $functions['studio_probe_proc']['arguments']);
        $this->assertFalse($functions->contains(fn (array $function): bool => in_array($function['schema'], ['pg_catalog', 'information_schema'], true)));

        $this->req('GET', '/'.$functions['studio_probe_sec']['id'])->assertOk()->assertJsonPath('data.name', 'studio_probe_sec')
            ->assertJsonFragment(['definition' => (string) DB::scalar('select pg_get_functiondef(?::bigint::oid)', [$functions['studio_probe_sec']['id']])]);
        $this->req('GET', '/999999999')->assertNotFound();
    }

    public function test_nothing_is_changed_while_the_switch_is_off(): void
    {
        $this->signIn();

        $this->req('POST', '', ['query' => self::CREATE])->assertForbidden();
        $this->req('DELETE', '/1')->assertForbidden();
        $this->assertNull($this->find('studio_probe_add'));
    }

    public function test_a_function_is_created_listed_and_dropped(): void
    {
        $admin = $this->signIn(true);

        $this->req('POST', '', ['query' => self::CREATE])->assertCreated();

        $function = collect($this->req('GET')->json('data'))->firstWhere('name', 'studio_probe_add');
        $this->assertSame('immutable', $function['volatility']);
        $this->assertSame('integer', $function['return_type']);
        $this->assertSame(3, (int) DB::scalar('select public.studio_probe_add(2)'));

        $this->req('DELETE', '/'.$function['id'])->assertOk();
        $this->assertNull($this->find('studio_probe_add'));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'studio', 'event' => 'function.dropped', 'causer_id' => $admin->id]);
    }

    public function test_only_one_create_function_statement_in_a_schema_of_the_user_is_accepted(): void
    {
        $this->signIn(true);

        foreach ([
            'drop table users',
            'select 1',
            ' -- hi'.PHP_EOL.'create function public.f() returns int language sql as \'select 1\'',
            'create function auth.f() returns int language sql as \'select 1\'',
            'create function "storage"."f"() returns int language sql as \'select 1\'',
            'create function pg_catalog.f() returns int language sql as \'select 1\'',
        ] as $query) {
            $this->req('POST', '', ['query' => $query])->assertStatus(422)->assertJsonValidationErrors('query');
        }

        $this->req('POST', '', ['query' => 'create function public.studio_probe_two() returns int language sql as \'select 1\'; drop table users'])->assertStatus(422);
        $this->assertSame(1, DB::table('users')->count());
        $this->assertNull($this->find('studio_probe_two'));
    }

    public function test_a_spelling_that_hides_the_schema_from_the_text_is_caught_by_the_catalog(): void
    {
        $this->signIn(true);
        DB::statement('create schema if not exists auth');

        foreach ([
            'create function auth/**/.studio_probe_hidden() returns int language sql as \'select 1\'',
            'create function auth -- x'.PHP_EOL.'.studio_probe_hidden() returns int language sql as \'select 1\'',
            'create function "auth" . studio_probe_hidden() returns int language sql as \'select 1\'',
            'create function  AUTH.studio_probe_hidden() returns int language sql as \'select 1\'',
            'create function pg_catalog/**/.studio_probe_hidden() returns int language sql as \'select 1\'',
            'create function "pg_catalog"/**/."studio_probe_hidden"() returns int language sql as \'select 1\'',
        ] as $query) {
            $this->req('POST', '', ['query' => $query])->assertStatus(422);
            $this->assertNull($this->find('studio_probe_hidden'), $query);
        }

        DB::statement('create function auth.studio_probe_existing() returns int language sql as \'select 1\'');
        $this->req('POST', '', ['query' => 'create or replace function auth/**/.studio_probe_existing() returns int language sql as \'select 2\''])
            ->assertStatus(422)->assertJsonPath('message', __('studio.function_schema'));
        $this->assertSame(1, (int) DB::scalar('select auth.studio_probe_existing()'));
    }

    public function test_a_member_is_refused_and_a_change_needs_a_recent_authentication(): void
    {
        $this->signIn(true, 'user');
        $this->req('GET')->assertForbidden();

        $this->signIn(true);
        $this->travel(10)->minutes();
        $this->req('GET')->assertOk();
        $this->req('POST', '', ['query' => self::CREATE])->assertStatus(403)->assertJsonPath('reauthentication_required', true);

        $this->send($this->device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->req('POST', '', ['query' => self::CREATE])->assertCreated();
    }

    private function find(string $name): ?object
    {
        return DB::selectOne('select oid from pg_proc where proname = ?', [$name]);
    }
}
