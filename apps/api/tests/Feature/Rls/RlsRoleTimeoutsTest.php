<?php

namespace Tests\Feature\Rls;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use SupabaseLaravel\Rest\Support\StatementTimeout;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Support\RoleSettings;
use Tests\Feature\Rls\Support\ActAsServiceKey;
use Tests\Feature\Rls\Support\InteractsWithRlsNotes;
use Tests\Feature\Rls\Support\RlsNote;
use Tests\TestCase;

/**
 * Role-level timeouts (`rls.role_timeouts`, anon 3s, authenticated 8s,
 * service_role untouched) recorded by the migration and set again,
 * transaction-local, by the `rls` middleware; the service role picked by
 * ApplyRowLevelSecurity::SERVICE_ATTRIBUTE when no user is resolved.
 */
class RlsRoleTimeoutsTest extends TestCase
{
    use InteractsWithRlsNotes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createNotesTable();
        $this->app['router']->aliasMiddleware('test.service-key', ActAsServiceKey::class);

        $context = fn () => (array) DB::selectOne(
            "select current_user as pg_user, auth.role() as role, current_setting('statement_timeout') as statement_timeout"
        );

        Route::middleware(['rls'])->get('_rls_timeouts/context', $context);
        Route::middleware(['rls'])->get('_rls_timeouts/sleep', fn () => (array) DB::selectOne('select pg_sleep(0.6) as slept'));
        Route::middleware(['test.service-key', 'rls'])->get('_rls_timeouts/service/context', $context);
        Route::middleware(['test.service-key', 'rls'])->get('_rls_timeouts/service/notes', fn () => RlsNote::orderBy('id')->pluck('id'));
    }

    public function test_the_migration_records_the_timeouts_on_the_roles_for_this_database(): void
    {
        $settings = collect(DB::select(<<<'SQL'
            select r.rolname, s.setconfig
            from pg_db_role_setting s
            join pg_roles r on r.oid = s.setrole
            join pg_database d on d.oid = s.setdatabase
            where d.datname = current_database() and r.rolname in ('anon', 'authenticated', 'service_role')
            SQL))->pluck('setconfig', 'rolname');

        $this->assertStringContainsString('statement_timeout=3s', (string) $settings['anon']);
        $this->assertStringContainsString('statement_timeout=8s', (string) $settings['authenticated']);
        $this->assertStringNotContainsString('statement_timeout', (string) ($settings['service_role'] ?? ''));
    }

    public function test_each_role_runs_with_its_own_statement_timeout(): void
    {
        $before = DB::selectOne("select current_setting('statement_timeout') as value")->value;

        $this->getJson('/_rls_timeouts/context')->assertOk()
            ->assertJsonPath('pg_user', 'anon')
            ->assertJsonPath('statement_timeout', '3s');

        $this->actingAs($this->makeUser());
        $this->getJson('/_rls_timeouts/context')->assertOk()
            ->assertJsonPath('pg_user', 'authenticated')
            ->assertJsonPath('statement_timeout', '8s');

        $this->assertSame($before, DB::selectOne("select current_setting('statement_timeout') as value")->value);
    }

    public function test_the_role_timeout_cancels_a_slow_statement(): void
    {
        config(['rls.role_timeouts.anon.statement_timeout' => '200ms']);

        $this->getJson('/_rls_timeouts/sleep')->assertStatus(500);

        config(['rls.role_timeouts.anon.statement_timeout' => '5s']);

        $this->getJson('/_rls_timeouts/sleep')->assertOk();
    }

    public function test_the_service_attribute_runs_as_service_role_without_a_user_and_a_user_still_wins(): void
    {
        $owner = $this->makeUser();
        $mine = $this->note($owner, 'mine');
        $hidden = $this->note($this->makeUser(), 'hidden');
        $before = DB::selectOne("select current_setting('statement_timeout') as value")->value;

        $this->getJson('/_rls_timeouts/service/context')->assertOk()
            ->assertJsonPath('pg_user', 'service_role')
            ->assertJsonPath('role', 'service_role')
            ->assertJsonPath('statement_timeout', $before);
        $this->getJson('/_rls_timeouts/service/notes')->assertOk()->assertExactJson([$mine->id, $hidden->id]);

        $this->actingAs($owner);
        $this->getJson('/_rls_timeouts/service/context')->assertOk()->assertJsonPath('pg_user', 'authenticated');
        $this->getJson('/_rls_timeouts/service/notes')->assertOk()->assertExactJson([$mine->id]);
    }

    public function test_the_settings_of_a_nested_context_do_not_leak_to_the_enclosing_one(): void
    {
        DB::statement("set local statement_timeout = '45s'");

        $inner = Rls::asService(function (): array {
            $inner = Rls::as('anon', [], fn () => DB::selectOne("select current_setting('statement_timeout') as value")->value, null, ['statement_timeout' => '3s']);

            return [$inner, DB::selectOne("select current_user as u, current_setting('statement_timeout') as value")];
        });

        $this->assertSame('3s', $inner[0]);
        $this->assertSame('service_role', $inner[1]->u);
        $this->assertSame('45s', $inner[1]->value);
        $this->assertSame('45s', DB::selectOne("select current_setting('statement_timeout') as value")->value);

        // A rolled back context puts the settings back as well.
        try {
            Rls::as('anon', [], fn () => DB::select('select 1/0'), null, ['statement_timeout' => '3s']);
            $this->fail('division by zero expected');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('division by zero', $exception->getMessage());
        }

        $this->assertSame('45s', DB::selectOne("select current_setting('statement_timeout') as value")->value);
    }

    public function test_the_rest_statement_timeout_gives_way_to_the_timeout_of_the_role(): void
    {
        $read = function (): string {
            return DB::transaction(function (): string {
                StatementTimeout::apply(DB::connection());

                return DB::selectOne("select current_setting('statement_timeout') as value")->value;
            });
        };

        $this->assertSame('3s', Rls::as('anon', [], $read, null, Rls::roleSettings('anon')));
        $this->assertSame('8s', Rls::as('authenticated', [], $read, null, Rls::roleSettings('authenticated')));
        $this->assertSame('8s', Rls::asService($read), 'service_role keeps rest.statement_timeout_ms (8000ms)');
    }

    public function test_settings_are_a_closed_list_of_durations(): void
    {
        config(['rls.role_timeouts.anon' => ['statement_timeout' => 1500, 'lock_timeout' => null, 'work_mem' => '1GB']]);
        $this->assertSame(['statement_timeout' => '1500ms'], RoleSettings::of(config(), 'anon'));

        config(['rls.role_timeouts.anon' => ['statement_timeout' => "3s'; drop table users; --"]]);
        $this->expectException(InvalidArgumentException::class);
        RoleSettings::of(config(), 'anon');
    }
}
