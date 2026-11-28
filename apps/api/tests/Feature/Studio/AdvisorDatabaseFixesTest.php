<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Services\Studio\Advisor\Finding;
use App\Services\Studio\Advisor\Rules\ExtensionInPublicRule;
use App\Services\Studio\Advisor\Rules\ForeignKeyWithoutIndexRule;
use App\Services\Studio\Advisor\Rules\RlsDisabledRule;
use App\Services\Studio\Advisor\Rules\SecretColumnsRule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use Tests\TestCase;

/**
 * The database side of the advisor's warnings: once migrated, the database
 * has an index on every foreign key, row level security on every table only
 * the service role reaches, no secret column readable by anon /
 * authenticated and no extension in `public`. Each fixing migration is also
 * run again on a fixture.
 */
class AdvisorDatabaseFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_migrated_database_has_no_finding_for_the_fixed_rules(): void
    {
        foreach ([ForeignKeyWithoutIndexRule::class, RlsDisabledRule::class, SecretColumnsRule::class, ExtensionInPublicRule::class] as $rule) {
            $findings = array_map(fn (Finding $finding): string => $finding->object, app($rule)->run());

            $this->assertSame([], $findings, $rule);
        }
    }

    public function test_the_foreign_key_migration_indexes_every_foreign_key_once(): void
    {
        DB::unprepared('create table adv_parent (id bigint primary key)');
        DB::unprepared('create table adv_child (id bigint primary key, parent_id bigint references adv_parent (id), other_id bigint)');
        DB::unprepared('alter table adv_child add constraint adv_child_again foreign key (parent_id) references adv_parent (id)');
        DB::unprepared('create table adv_taken (id bigint primary key, parent_id bigint references adv_parent (id))');
        DB::unprepared('create index adv_taken_parent_id_idx on adv_child (other_id)');

        $this->migration('2026_11_29_100000_index_foreign_keys.php')->up();
        $this->migration('2026_11_29_100000_index_foreign_keys.php')->up();

        $this->assertSame(['adv_child_parent_id_idx', 'adv_child_pkey'], $this->indexes('adv_child', except: 'adv_taken_parent_id_idx'));
        $taken = $this->indexes('adv_taken');
        $this->assertCount(2, $taken);
        $this->assertMatchesRegularExpression('/^adv_taken_parent_id_[0-9a-f]{8}_idx$/', $taken[0]);
        $this->assertSame([], app(ForeignKeyWithoutIndexRule::class)->run());
    }

    public function test_the_rls_migration_enables_rls_only_where_nobody_else_is_granted(): void
    {
        DB::unprepared('create table adv_service_only (id int primary key)');
        DB::unprepared('grant all on adv_service_only to service_role');
        DB::unprepared('create table adv_granted (id int primary key)');
        DB::unprepared('grant select on adv_granted to anon');
        DB::unprepared('create table adv_column_granted (id int primary key, note text)');
        DB::unprepared('grant select (note) on adv_column_granted to authenticated');
        DB::unprepared('create table adv_public (id int primary key)');
        DB::unprepared('grant select on adv_public to public');

        $this->migration('2026_11_29_100100_enable_rls_on_unexposed_tables.php')->up();

        $this->assertTrue($this->rls('adv_service_only'));
        $this->assertFalse($this->rls('adv_granted'));
        $this->assertFalse($this->rls('adv_column_granted'));
        $this->assertFalse($this->rls('adv_public'));
    }

    public function test_the_rls_migration_does_nothing_while_the_service_role_cannot_bypass_rls(): void
    {
        DB::unprepared('create table adv_service_only (id int primary key)');
        config(['rls.roles.service' => 'adv_weak_service']);
        DB::unprepared('create role adv_weak_service nologin');

        try {
            $this->migration('2026_11_29_100100_enable_rls_on_unexposed_tables.php')->up();
        } finally {
            DB::unprepared('drop role adv_weak_service');
        }

        $this->assertFalse($this->rls('adv_service_only'));
    }

    public function test_an_internal_table_is_not_reported_unless_the_data_api_serves_it(): void
    {
        DB::unprepared('create table adv_framework (id int primary key)');
        DB::unprepared('create table adv_keyed (id int primary key)');
        DB::unprepared('create table adv_business (id int primary key)');
        config(['rls.grants.internal' => [...(array) config('rls.grants.internal'), 'adv_framework', 'adv_keyed' => ['anon' => ['select']]]]);

        $objects = fn (): array => array_map(fn (Finding $finding): string => $finding->object.':'.$finding->severity, app(RlsDisabledRule::class)->run());

        $this->assertSame(['public.adv_business:warning'], $objects());

        $this->app->instance(ResourceRegistry::class, new ResourceRegistry(['adv_keyed' => ['controller' => 'App\Nothing']]));
        $this->assertSame(['public.adv_business:warning', 'public.adv_keyed:critical'], $objects());
    }

    public function test_the_extensions_live_in_their_schema_and_still_resolve(): void
    {
        $schemas = collect(DB::select('select e.extname, n.nspname from pg_extension e join pg_namespace n on n.oid = e.extnamespace'))->pluck('nspname', 'extname');

        $this->assertSame('extensions', $schemas['pgcrypto']);
        $this->assertSame(64, strlen((string) DB::selectOne("select encode(digest('a', 'sha256'), 'hex') as hash")->hash));
        $this->assertTrue((bool) DB::selectOne("select has_schema_privilege('authenticated', 'extensions', 'USAGE') as ok")->ok);
        $this->assertSame(['public', 'extensions'], array_values(array_intersect(['public', 'extensions'], explode(',', str_replace(' ', '', (string) DB::selectOne('show search_path')->search_path)))));

        if (isset($schemas['vector'])) {
            $this->assertSame('extensions', $schemas['vector']);
            $this->assertSame('1', (string) DB::selectOne("select ('[1,0]'::vector <=> '[1,0]'::vector)::int + 1 as one")->one);
        }

        $this->migration('2026_11_29_100300_move_extensions_out_of_public.php')->up();
        $this->assertSame([], app(ExtensionInPublicRule::class)->run());
    }

    public function test_a_trusted_extension_of_the_connection_role_is_moved_without_a_superuser(): void
    {
        if (DB::selectOne("select 1 as ok from pg_available_extensions where name = 'hstore' and installed_version is null") === null) {
            $this->markTestSkipped('hstore is not available, or already installed, on this server.');
        }

        // A role like the one of a project: it owns what it creates, it is no superuser.
        DB::unprepared('create role adv_project_owner nologin');
        DB::unprepared('grant create on database '.DB::selectOne('select quote_ident(current_database()) as name')->name.' to adv_project_owner');
        DB::unprepared('grant usage, create on schema public, extensions to adv_project_owner');

        try {
            DB::unprepared('set local role adv_project_owner');
            DB::unprepared('create extension hstore schema public');
            // ALTER EXTENSION is refused (the objects of a trusted extension belong to the bootstrap superuser): dropped and created again.
            $this->migration('2026_11_29_100300_move_extensions_out_of_public.php')->up();
        } finally {
            DB::unprepared('reset role');
        }

        $this->assertSame('extensions', DB::selectOne("select extnamespace::regnamespace::text as schema from pg_extension where extname = 'hstore'")->schema);
        $this->assertSame('1', (string) DB::selectOne("select ('a=>1'::hstore) -> 'a' as value")->value);
    }

    private function migration(string $file): Migration
    {
        return require base_path('database/migrations/'.$file);
    }

    /**
     * @return list<string>
     */
    private function indexes(string $table, ?string $except = null): array
    {
        return array_values(array_filter(
            array_map(fn (object $row): string => (string) $row->indexname, DB::select('select indexname from pg_indexes where tablename = ? order by indexname', [$table])),
            fn (string $name): bool => $name !== $except,
        ));
    }

    private function rls(string $table): bool
    {
        return (bool) DB::selectOne('select relrowsecurity from pg_class where oid = ?::regclass', [$table])->relrowsecurity;
    }
}
