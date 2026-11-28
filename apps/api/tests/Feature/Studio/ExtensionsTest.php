<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use Illuminate\Support\Facades\DB;

/**
 * Studio > Database > Extensions: an administrator reads what the server
 * offers and what is installed; enabling and disabling need the switch and
 * a recent authentication, and only touch an extension the server offers
 * in a schema that exists and is not the platform's.
 */
class ExtensionsTest extends DatabaseObjectsTestCase
{
    protected function switch(): string
    {
        return 'extensions';
    }

    protected function url(): string
    {
        return '/api/studio/extensions';
    }

    public function test_an_administrator_lists_the_available_extensions_with_their_state(): void
    {
        $this->signIn();

        $response = $this->req('GET')->assertOk()->assertJsonPath('meta.writable', false);
        $extensions = collect($response->json('data'))->keyBy('name');

        $this->assertTrue($extensions['plpgsql']['installed']);
        $this->assertSame('pg_catalog', $extensions['plpgsql']['schema']);
        $this->assertTrue($extensions['plpgsql']['protected']);
        $this->assertFalse($extensions['citext']['installed']);
        $this->assertNull($extensions['citext']['installed_version']);
        $this->assertNotNull($extensions['citext']['default_version']);
        $this->assertContains('public', $response->json('meta.schemas'));
        $this->assertNotContains('pg_catalog', $response->json('meta.schemas'));
    }

    public function test_nothing_is_changed_while_the_switch_is_off(): void
    {
        $this->signIn();

        $this->req('POST', '', ['name' => 'citext'])->assertForbidden();
        $this->req('DELETE', '/citext')->assertForbidden();
        $this->assertFalse($this->installed('citext'));
    }

    public function test_an_extension_is_enabled_in_a_schema_then_disabled(): void
    {
        $admin = $this->signIn(true);
        DB::statement('create schema studio_ext');

        $this->req('POST', '', ['name' => 'citext', 'schema' => 'studio_ext'])->assertCreated();

        $citext = collect($this->req('GET')->json('data'))->firstWhere('name', 'citext');
        $this->assertTrue($citext['installed']);
        $this->assertSame('studio_ext', $citext['schema']);

        $this->req('DELETE', '/citext')->assertOk();
        $this->assertFalse($this->installed('citext'));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'studio', 'event' => 'extension.disabled', 'causer_id' => $admin->id]);
    }

    public function test_an_unknown_extension_a_bad_schema_and_a_protected_one_are_refused(): void
    {
        $this->signIn(true);

        $this->req('POST', '', ['name' => 'no_such_extension'])->assertNotFound();
        $this->req('POST', '', ['name' => 'citext', 'schema' => 'no_such_schema'])->assertStatus(422);
        $this->req('POST', '', ['name' => 'citext', 'schema' => 'pg_catalog'])->assertStatus(422);
        $this->req('POST', '', ['name' => 'citext; drop table users'])->assertStatus(422);
        $this->req('DELETE', '/plpgsql')->assertForbidden();
        $this->req('DELETE', '/hstore')->assertNotFound();
        $this->assertFalse($this->installed('citext'));
    }

    public function test_a_member_is_refused_and_a_change_needs_a_recent_authentication(): void
    {
        $this->signIn(true, 'user');
        $this->req('GET')->assertForbidden();

        $this->signIn(true);
        $this->travel(10)->minutes();
        $this->req('GET')->assertOk();
        $this->req('POST', '', ['name' => 'citext'])->assertStatus(403)->assertJsonPath('reauthentication_required', true);

        $this->send($this->device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->req('POST', '', ['name' => 'citext'])->assertCreated();
        $this->assertTrue($this->installed('citext'));
    }

    private function installed(string $name): bool
    {
        return DB::selectOne('select 1 as found from pg_extension where extname = ?', [$name]) !== null;
    }
}
