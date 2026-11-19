<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\User;
use App\Services\Studio\Advisor\AdvisorRule;
use App\Services\Studio\Advisor\Rules\CacheHitRatioRule;
use App\Services\Studio\Advisor\Rules\DuplicateIndexRule;
use App\Services\Studio\Advisor\Rules\ForeignKeyWithoutIndexRule;
use App\Services\Studio\Advisor\Rules\OpenPolicyRule;
use App\Services\Studio\Advisor\Rules\RlsDisabledRule;
use App\Services\Studio\Advisor\Rules\RlsNoPolicyRule;
use App\Services\Studio\Advisor\Rules\SecretColumnsRule;
use App\Services\Studio\Advisor\Rules\SecurityDefinerRule;
use App\Services\Studio\Advisor\Rules\SlowStatementsRule;
use App\Services\Studio\Advisor\Rules\UnusedIndexRule;
use App\Services\Studio\Advisor\RuleUnavailable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use Tests\TestCase;

/**
 * Studio > Advisor: findings computed from the catalogs. Each rule is
 * checked against fixtures created in the test database (inside the test
 * transaction): a table without RLS, a table with RLS and no policy, a
 * foreign key without index, a SECURITY DEFINER function without
 * search_path, an unused and a duplicate index, an open policy and a
 * readable secret column. No accented text is put in SQL: the CI database
 * is SQL_ASCII.
 */
class AdvisorTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/studio/advisor';

    protected function setUp(): void
    {
        parent::setUp();

        config(['studio.advisor.unused_index_min_bytes' => 0]);
    }

    public function test_an_administrator_reads_the_report(): void
    {
        $this->signIn('admin');

        $response = $this->getJson(self::URL)->assertOk()->assertJsonStructure(['data' => [
            'checked_at', 'cached',
            'summary' => ['critical', 'warning', 'info', 'dismissed'],
            'rules' => [['id', 'category', 'available', 'reason', 'hint', 'count']],
            'findings',
        ]]);

        $ids = array_column($response->json('data.rules'), 'id');
        $this->assertEqualsCanonicalizing(
            array_map(fn (string $class): string => app($class)->id(), config('studio.advisor.rules')),
            $ids,
        );
        foreach ([
            'rls_disabled', 'rls_no_policy', 'open_policy', 'secret_columns', 'security_definer_search_path', 'extension_in_public',
            'login_without_password', 'superuser_roles', 'ssl_off', 'fk_without_index', 'unused_index', 'duplicate_index',
            'seq_scan_heavy', 'dead_tuples', 'slow_statements', 'cache_hit_ratio',
        ] as $expected) {
            $this->assertContains($expected, $ids);
        }
        foreach ($response->json('data.rules') as $rule) {
            $this->assertContains($rule['category'], ['security', 'performance']);
        }
        foreach ($response->json('data.findings') as $finding) {
            $this->assertSame(['rule', 'category', 'severity', 'object', 'params', 'fix', 'dismissed'], array_keys($finding));
            $this->assertContains($finding['severity'], ['critical', 'warning', 'info']);
        }
    }

    public function test_only_an_administrator_reads_and_dismisses(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL.'/dismissals', ['rule' => 'rls_disabled', 'object' => 'public.x'])->assertUnauthorized();

        $this->signIn('user');

        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL.'/dismissals', ['rule' => 'rls_disabled', 'object' => 'public.x'])->assertForbidden();
        $this->deleteJson(self::URL.'/dismissals', ['rule' => 'rls_disabled', 'object' => 'public.x'])->assertForbidden();
        $this->assertSame(0, DB::table('studio_advisor_dismissals')->count());
    }

    public function test_a_table_without_rls_is_critical_when_the_data_api_serves_it(): void
    {
        $this->signIn('admin');
        DB::unprepared('create table adv_plain (id int primary key, note text)');
        DB::unprepared('create table adv_served (id int primary key)');
        $this->app->instance(ResourceRegistry::class, new ResourceRegistry(['adv_served' => ['controller' => 'App\Nothing']]));

        $plain = $this->finding('rls_disabled', 'public.adv_plain');
        $this->assertSame('warning', $plain['severity']);
        $this->assertSame('security', $plain['category']);
        $this->assertSame('alter table "public"."adv_plain" enable row level security;', $plain['fix']);
        $this->assertSame(['schema' => 'public', 'table' => 'adv_plain', 'exposed' => false], $plain['params']);

        $served = $this->finding('rls_disabled', 'public.adv_served');
        $this->assertSame('critical', $served['severity']);
        $this->assertTrue($served['params']['exposed']);
    }

    public function test_a_table_with_rls_and_no_policy_is_reported_until_it_has_one(): void
    {
        $this->signIn('admin');
        DB::unprepared('create table adv_locked (id int primary key)');
        DB::unprepared('alter table adv_locked enable row level security');

        $locked = $this->finding('rls_no_policy', 'public.adv_locked');
        $this->assertStringContainsString('create policy "adv_locked_select" on "public"."adv_locked"', $locked['fix']);
        $this->assertNull($this->findingOrNull('rls_disabled', 'public.adv_locked'));

        DB::unprepared('create policy adv_locked_all on adv_locked for select to authenticated using (id > 0)');
        $this->assertNull($this->findingOrNull('rls_no_policy', 'public.adv_locked', refresh: true));
    }

    public function test_an_open_policy_on_a_sensitive_table_is_critical(): void
    {
        $this->signIn('admin');
        DB::unprepared('create table adv_user_tokens (id int primary key)');
        DB::unprepared('alter table adv_user_tokens enable row level security');
        DB::unprepared('create policy adv_open on adv_user_tokens for select to public using (true)');
        DB::unprepared('create table adv_harmless (id int primary key)');
        DB::unprepared('alter table adv_harmless enable row level security');
        DB::unprepared('create policy adv_open on adv_harmless for select to public using (true)');
        DB::unprepared('create table adv_orders (id int primary key)');
        DB::unprepared('alter table adv_orders enable row level security');
        DB::unprepared('create policy adv_scoped on adv_orders for select to public using (id > 0)');

        $open = $this->finding('open_policy', 'public.adv_user_tokens#adv_open');
        $this->assertSame('critical', $open['severity']);
        $this->assertSame('public', $open['params']['to']);
        $this->assertSame('drop policy "adv_open" on "public"."adv_user_tokens";', $open['fix']);
        $this->assertNull($this->findingOrNull('open_policy', 'public.adv_harmless#adv_open'));
        $this->assertNull($this->findingOrNull('open_policy', 'public.adv_orders#adv_scoped'));
    }

    public function test_a_secret_column_readable_by_anon_is_reported(): void
    {
        $this->signIn('admin');
        DB::unprepared("do \$\$ begin if not exists (select 1 from pg_roles where rolname = 'anon') then create role anon nologin; end if; end \$\$");
        DB::unprepared('create table adv_accounts (id int primary key, email text, api_token text)');
        DB::unprepared('grant select on table adv_accounts to anon');
        DB::unprepared('create table adv_fine (id int primary key, title text)');
        DB::unprepared('grant select on table adv_fine to anon');

        $finding = $this->finding('secret_columns', 'public.adv_accounts');
        $this->assertSame('critical', $finding['severity']);
        $this->assertSame('api_token', $finding['params']['columns']);
        $this->assertSame('anon', $finding['params']['roles']);
        $this->assertStringContainsString('revoke select on table "public"."adv_accounts" from anon;', $finding['fix']);
        $this->assertStringContainsString('grant select ("id", "email") on table "public"."adv_accounts" to anon;', $finding['fix']);
        $this->assertNull($this->findingOrNull('secret_columns', 'public.adv_fine'));

        DB::unprepared('alter table adv_accounts enable row level security');
        $this->assertSame('warning', $this->finding('secret_columns', 'public.adv_accounts', refresh: true)['severity']);
    }

    public function test_an_internal_laravel_table_is_not_reported_for_its_secret_columns(): void
    {
        $this->signIn('admin');
        DB::unprepared("do \$\$ begin if not exists (select 1 from pg_roles where rolname = 'anon') then create role anon nologin; end if; end \$\$");
        DB::unprepared('create table adv_resets (email text primary key, token text)');
        DB::unprepared('grant select on table adv_resets to anon');
        config(['rls.grants.internal' => ['adv_resets']]);

        // Laravel reads it under the request's role: revoking would break it.
        $this->assertNull($this->findingOrNull('secret_columns', 'public.adv_resets', refresh: true));
    }

    public function test_a_security_definer_function_without_search_path_is_reported(): void
    {
        $this->signIn('admin');
        DB::unprepared("create function adv_definer(x int) returns int language sql security definer as 'select 1'");
        DB::unprepared("create function adv_pinned() returns int language sql security definer set search_path = '' as 'select 1'");
        DB::unprepared("create function adv_invoker() returns int language sql as 'select 1'");

        $finding = $this->finding('security_definer_search_path', 'public.adv_definer(x integer)');
        $this->assertSame('warning', $finding['severity']);
        $this->assertSame('alter function "public"."adv_definer"(x integer) set search_path = \'\';', $finding['fix']);
        $this->assertNull($this->findingOrNull('security_definer_search_path', 'public.adv_pinned()'));
        $this->assertNull($this->findingOrNull('security_definer_search_path', 'public.adv_invoker()'));
    }

    public function test_a_foreign_key_without_index_is_reported_and_an_indexed_one_is_not(): void
    {
        $this->signIn('admin');
        DB::unprepared('create table adv_parent (id int primary key)');
        DB::unprepared('create table adv_child (id int primary key, parent_id int references adv_parent (id))');
        DB::unprepared('create table adv_child_ok (id int primary key, parent_id int references adv_parent (id))');
        DB::unprepared('create index adv_child_ok_parent on adv_child_ok (parent_id)');
        DB::unprepared('create table adv_child_multi (a int, b int, primary key (a, b), foreign key (a) references adv_parent (id))');

        $finding = $this->finding('fk_without_index', 'public.adv_child#adv_child_parent_id_fkey');
        $this->assertSame('warning', $finding['severity']);
        $this->assertSame('performance', $finding['category']);
        $this->assertSame('create index concurrently if not exists "adv_child_parent_id_idx" on "public"."adv_child" (parent_id);', $finding['fix']);
        $this->assertNull($this->findingOrNull('fk_without_index', 'public.adv_child_ok#adv_child_ok_parent_id_fkey'));
        // The primary key (a, b) starts with the column of the key: it covers it.
        $this->assertNull($this->findingOrNull('fk_without_index', 'public.adv_child_multi#adv_child_multi_a_fkey'));
    }

    public function test_an_unused_index_is_reported_but_not_a_unique_one(): void
    {
        $this->signIn('admin');
        DB::unprepared('create table adv_scanned (id int primary key, label text, code text unique)');
        DB::unprepared('create index adv_unused_label on adv_scanned (label)');

        $finding = $this->finding('unused_index', 'public.adv_unused_label');
        $this->assertSame('info', $finding['severity']);
        $this->assertSame('drop index concurrently if exists "public"."adv_unused_label";', $finding['fix']);
        $this->assertNull($this->findingOrNull('unused_index', 'public.adv_scanned_pkey'));
        $this->assertNull($this->findingOrNull('unused_index', 'public.adv_scanned_code_key'));

        config(['studio.advisor.unused_index_min_bytes' => 100 * 1024 * 1024]);
        $this->assertNull($this->findingOrNull('unused_index', 'public.adv_unused_label', refresh: true));
    }

    public function test_duplicate_indexes_are_reported_and_the_constraint_one_is_kept(): void
    {
        $this->signIn('admin');
        DB::unprepared('create table adv_twice (id int primary key, label text)');
        DB::unprepared('create index adv_twice_a on adv_twice (label)');
        DB::unprepared('create index adv_twice_b on adv_twice (label)');
        DB::unprepared('create index adv_twice_id on adv_twice (id)');

        $finding = $this->finding('duplicate_index', 'public.adv_twice#adv_twice_b');
        $this->assertSame('adv_twice_a', $finding['params']['kept']);
        $this->assertSame('drop index concurrently if exists "public"."adv_twice_b";', $finding['fix']);

        $byId = $this->finding('duplicate_index', 'public.adv_twice#adv_twice_id');
        $this->assertSame('adv_twice_pkey', $byId['params']['kept']);
    }

    public function test_pg_stat_statements_is_unavailable_with_a_hint_when_it_is_not_installed(): void
    {
        $this->signIn('admin');
        $installed = DB::selectOne("select count(*) as n from pg_extension where extname = 'pg_stat_statements'")->n > 0;
        if ($installed) {
            $this->markTestSkipped('pg_stat_statements is installed here.');
        }

        $rule = collect($this->getJson(self::URL)->assertOk()->json('data.rules'))->firstWhere('id', 'slow_statements');

        $this->assertFalse($rule['available']);
        $this->assertSame('extension_missing', $rule['reason']);
        $this->assertSame(SlowStatementsRule::HINT, $rule['hint']);
        $this->assertSame(0, $rule['count']);
        $this->assertSame(0, DB::selectOne("select count(*) as n from pg_extension where extname = 'pg_stat_statements'")->n, 'the extension is never created');
    }

    public function test_a_rule_that_cannot_run_is_unavailable_and_the_others_still_answer(): void
    {
        $this->signIn('admin');
        DB::unprepared('create table adv_plain (id int primary key)');
        config(['studio.advisor.rules' => [
            ExplodingAdvisorRule::class,
            MissingPrivilegeAdvisorRule::class,
            UnavailableAdvisorRule::class,
            RlsDisabledRule::class,
        ]]);

        $data = $this->getJson(self::URL)->assertOk()->json('data');
        $rules = collect($data['rules'])->keyBy('id');

        $this->assertFalse($rules['exploding']['available']);
        $this->assertSame('error', $rules['exploding']['reason']);
        $this->assertFalse($rules['no_privilege']['available']);
        $this->assertSame('insufficient_privilege', $rules['no_privilege']['reason']);
        $this->assertFalse($rules['unavailable']['available']);
        $this->assertSame('extension_missing', $rules['unavailable']['reason']);
        $this->assertSame('Install it.', $rules['unavailable']['hint']);
        $this->assertTrue($rules['rls_disabled']['available']);
        $this->assertGreaterThan(0, $rules['rls_disabled']['count']);
        $this->assertNotNull(collect($data['findings'])->first(fn (array $f): bool => $f['object'] === 'public.adv_plain'));
        $this->assertStringNotContainsString('secret-host', (string) json_encode($data));
    }

    public function test_the_result_is_cached_for_a_minute_and_the_button_recomputes_it(): void
    {
        $this->signIn('admin');

        $first = $this->getJson(self::URL)->assertOk()->assertJsonPath('data.cached', false);
        DB::unprepared('create table adv_later (id int primary key)');

        $second = $this->getJson(self::URL)->assertOk()->assertJsonPath('data.cached', true);
        $this->assertSame($first->json('data.checked_at'), $second->json('data.checked_at'));
        $this->assertNull($this->findingOrNull('rls_disabled', 'public.adv_later', cached: true));

        $this->getJson(self::URL.'?refresh=1')->assertOk()->assertJsonPath('data.cached', false);
        $this->assertNotNull($this->findingOrNull('rls_disabled', 'public.adv_later', cached: true));

        $this->assertTrue(Cache::has('studio.advisor.report'));
    }

    public function test_a_finding_is_dismissed_per_object_and_shown_again(): void
    {
        $admin = $this->signIn('admin');
        DB::unprepared('create table adv_hidden (id int primary key)');
        DB::unprepared('create table adv_kept (id int primary key)');

        $before = $this->getJson(self::URL)->assertOk()->json('data.summary.warning');

        $this->postJson(self::URL.'/dismissals', ['rule' => 'rls_disabled', 'object' => 'public.adv_hidden'])
            ->assertCreated()->assertJsonPath('data.dismissed', true);
        // Twice is the same row.
        $this->postJson(self::URL.'/dismissals', ['rule' => 'rls_disabled', 'object' => 'public.adv_hidden'])->assertCreated();
        $this->assertSame(1, DB::table('studio_advisor_dismissals')->count());

        // The cached findings are kept: the dismissal shows at once.
        $after = $this->getJson(self::URL)->assertOk()->assertJsonPath('data.cached', true);
        $this->assertTrue($this->pick($after, 'rls_disabled', 'public.adv_hidden')['dismissed']);
        $this->assertFalse($this->pick($after, 'rls_disabled', 'public.adv_kept')['dismissed']);
        $this->assertSame($before - 1, $after->json('data.summary.warning'));
        $this->assertSame(1, $after->json('data.summary.dismissed'));
        $this->assertSame($admin->id, (int) DB::table('studio_advisor_dismissals')->value('dismissed_by'));

        $this->deleteJson(self::URL.'/dismissals', ['rule' => 'rls_disabled', 'object' => 'public.adv_hidden'])
            ->assertOk()->assertJsonPath('data.dismissed', false);
        $again = $this->getJson(self::URL)->assertOk();
        $this->assertFalse($this->pick($again, 'rls_disabled', 'public.adv_hidden')['dismissed']);
        $this->assertSame($before, $again->json('data.summary.warning'));
        $this->assertSame(0, DB::table('studio_advisor_dismissals')->count());

        $this->assertSame(['advisor.dismissed', 'advisor.dismissed', 'advisor.restored'], Activity::query()->where('log_name', 'studio')->orderBy('id')->pluck('event')->all());
    }

    public function test_a_dismissal_needs_a_known_rule_and_an_object(): void
    {
        $this->signIn('admin');

        $this->postJson(self::URL.'/dismissals', ['rule' => 'nope', 'object' => 'public.x'])->assertStatus(422);
        $this->postJson(self::URL.'/dismissals', ['rule' => 'rls_disabled'])->assertStatus(422)->assertJsonValidationErrors('object');
        $this->postJson(self::URL.'/dismissals', ['object' => 'public.x'])->assertStatus(422)->assertJsonValidationErrors('rule');
        $this->assertSame(0, DB::table('studio_advisor_dismissals')->count());
    }

    public function test_the_rules_that_need_thresholds_stay_quiet_on_a_small_database(): void
    {
        $this->signIn('admin');
        config(['studio.advisor.rules' => [CacheHitRatioRule::class, DuplicateIndexRule::class, ForeignKeyWithoutIndexRule::class, OpenPolicyRule::class, RlsNoPolicyRule::class, SecretColumnsRule::class, SecurityDefinerRule::class, UnusedIndexRule::class]]);
        config(['studio.advisor.cache_hit_min_blocks' => PHP_INT_MAX]);

        $rules = collect($this->getJson(self::URL)->assertOk()->json('data.rules'));

        $this->assertTrue($rules->every(fn (array $rule): bool => $rule['available']));
        $this->assertSame(0, $rules->firstWhere('id', 'cache_hit_ratio')['count']);
    }

    /**
     * @return array<string, mixed>
     */
    private function finding(string $rule, string $object, bool $refresh = false): array
    {
        $finding = $this->findingOrNull($rule, $object, $refresh);
        $this->assertNotNull($finding, "No {$rule} finding for {$object}");

        return $finding;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findingOrNull(string $rule, string $object, bool $refresh = false, bool $cached = false): ?array
    {
        $response = $this->getJson(self::URL.($refresh || ! $cached ? '?refresh=1' : ''))->assertOk();

        return $this->pickOrNull($response, $rule, $object);
    }

    /**
     * @return array<string, mixed>
     */
    private function pick(TestResponse $response, string $rule, string $object): array
    {
        $found = $this->pickOrNull($response, $rule, $object);
        $this->assertNotNull($found, "No {$rule} finding for {$object}");

        return $found;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function pickOrNull(TestResponse $response, string $rule, string $object): ?array
    {
        return collect($response->json('data.findings'))->first(fn (array $finding): bool => $finding['rule'] === $rule && $finding['object'] === $object);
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

final class ExplodingAdvisorRule implements AdvisorRule
{
    public function id(): string
    {
        return 'exploding';
    }

    public function category(): string
    {
        return self::SECURITY;
    }

    public function run(): array
    {
        throw new RuntimeException('boom (secret-host)');
    }
}

final class MissingPrivilegeAdvisorRule implements AdvisorRule
{
    public function id(): string
    {
        return 'no_privilege';
    }

    public function category(): string
    {
        return self::PERFORMANCE;
    }

    public function run(): array
    {
        $previous = new \PDOException('permission denied for view pg_authid (secret-host)');
        $previous->errorInfo = ['42501'];
        // The code of a PDOException is the SQLSTATE, a string: set by reflection.
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($previous, '42501');

        throw new QueryException('pgsql', 'select 1', [], $previous);
    }
}

final class UnavailableAdvisorRule implements AdvisorRule
{
    public function id(): string
    {
        return 'unavailable';
    }

    public function category(): string
    {
        return self::PERFORMANCE;
    }

    public function run(): array
    {
        throw new RuleUnavailable('extension_missing', 'Install it.');
    }
}
