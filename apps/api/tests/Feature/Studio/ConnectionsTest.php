<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\User;
use App\Services\Studio\DatabaseProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PDO;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Connections: the sessions of the database, and the two actions
 * on one of them. The accepted cases act on a backend this test opens on a
 * second connection (and that is gone afterwards); the refused ones are the
 * request's own backend, a backend that is not a client, a protected
 * application and a superuser.
 */
class ConnectionsTest extends AuthTestCase
{
    private const URL = '/api/studio/connections';

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    /** @var list<PDO> */
    private array $backends = [];

    protected function tearDown(): void
    {
        $this->backends = [];

        parent::tearDown();
    }

    public function test_the_sessions_are_listed_with_a_summary(): void
    {
        $this->actAs('admin');
        $backend = $this->openBackend('conn_test_listed');

        $response = $this->read()->assertOk()->assertJsonStructure(['data' => [
            'available', 'reason', 'checked_at', 'applications',
            'summary' => ['total', 'active', 'idle', 'idle_in_transaction', 'waiting', 'max_connections', 'usage_percent', 'longest_transaction_seconds'],
            'items' => [['pid', 'user', 'application_name', 'client_addr', 'state', 'wait_event_type', 'wait_event', 'backend_type', 'query_start', 'query_seconds', 'state_seconds', 'xact_seconds', 'query', 'blocked', 'blocked_by', 'ssl', 'ssl_version', 'is_self', 'is_superuser', 'protected_reason']],
            'meta' => ['allow_superuser_kill', 'max_rows'],
        ]]);

        $this->assertTrue($response->json('data.available'));
        $this->assertGreaterThanOrEqual(2, $response->json('data.summary.total'));
        $this->assertGreaterThan(0, $response->json('data.summary.max_connections'));
        $this->assertContains('conn_test_listed', $response->json('data.applications'));

        $mine = collect($response->json('data.items'))->firstWhere('pid', $backend['pid']);
        $this->assertNotNull($mine);
        $this->assertSame('conn_test_listed', $mine['application_name']);
        $this->assertSame('idle', $mine['state']);
        $this->assertSame('client backend', $mine['backend_type']);
        $this->assertFalse($mine['blocked']);
        $this->assertSame([], $mine['blocked_by']);
        $this->assertFalse($mine['is_self']);
        $this->assertLessThanOrEqual(2000, strlen((string) $mine['query']));

        $self = collect($response->json('data.items'))->firstWhere('is_self', true);
        $this->assertSame('own_backend', $self['protected_reason']);
    }

    public function test_the_filters_narrow_the_list(): void
    {
        $this->actAs('admin');
        $idle = $this->openBackend('conn_test_idle');
        $transaction = $this->openBackend('conn_test_transaction');
        $transaction['pdo']->exec('begin');

        $pids = fn (TestResponse $response): array => array_column($response->json('data.items'), 'pid');

        $inTransaction = $pids($this->read(['state' => 'idle_in_transaction'])->assertOk());
        $this->assertContains($transaction['pid'], $inTransaction);
        $this->assertNotContains($idle['pid'], $inTransaction);

        $active = $pids($this->read(['state' => 'active'])->assertOk());
        $this->assertNotContains($idle['pid'], $active);
        $this->assertNotContains($transaction['pid'], $active);

        $this->assertNotContains($idle['pid'], $pids($this->read(['state' => 'blocked'])->assertOk()));

        $byApplication = $this->read(['application' => 'conn_test_idle'])->assertOk();
        $this->assertSame([$idle['pid']], $pids($byApplication));

        $this->read(['state' => 'nonsense'])->assertStatus(422);
    }

    public function test_only_an_administrator_reads_and_acts(): void
    {
        $this->assertSame(401, $this->send($this->device, 'GET', self::URL)->status());
        $this->assertSame(401, $this->send($this->device, 'POST', self::URL.'/1/cancel')->status());

        $this->actAs('user');
        $backend = $this->openBackend('conn_test_forbidden');

        $this->read()->assertForbidden();
        $this->act($backend['pid'], 'cancel')->assertForbidden();
        $this->act($backend['pid'], 'terminate')->assertForbidden();
        $this->assertTrue($this->alive($backend['pid']));
    }

    public function test_the_actions_need_a_recent_authentication(): void
    {
        $this->actAs('admin');
        config(['studio.connections.allow_superuser_kill' => true]);
        $backend = $this->openBackend('conn_test_reauth');

        $this->travel(10)->minutes();

        $this->read()->assertOk();
        $this->act($backend['pid'], 'cancel')->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->act($backend['pid'], 'terminate')->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->assertTrue($this->alive($backend['pid']));

        $this->send($this->device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->act($backend['pid'], 'terminate')->assertOk();
    }

    public function test_a_backend_opened_by_the_test_can_be_cancelled_then_terminated(): void
    {
        $admin = $this->actAs('admin');
        config(['studio.connections.allow_superuser_kill' => true]);
        $backend = $this->openBackend('conn_test_victim');
        $backend['pdo']->exec('begin');
        $backend['pdo']->query("select 'a secret '||repeat('x', 400)");

        $this->act($backend['pid'], 'cancel')->assertOk()
            ->assertJsonPath('data.pid', $backend['pid'])
            ->assertJsonPath('data.action', 'cancel')
            ->assertJsonPath('data.signalled', true);
        $this->assertTrue($this->alive($backend['pid']), 'cancelling a query keeps the connection');

        $this->act($backend['pid'], 'terminate')->assertOk()->assertJsonPath('data.action', 'terminate');
        $this->assertTrue($this->waitUntilGone($backend['pid']), 'the terminated backend is gone');

        $this->act($backend['pid'], 'terminate')->assertStatus(404)->assertJsonPath('reason', 'not_found');

        $logged = Activity::query()->where('log_name', 'studio')->whereIn('event', ['connection.cancelled', 'connection.terminated'])->orderBy('id')->get();
        $this->assertCount(2, $logged);
        $this->assertSame($admin->id, $logged[0]->causer_id);
        $this->assertSame($backend['pid'], $logged[0]->properties['pid']);
        $this->assertSame('conn_test_victim', $logged[0]->properties['application']);
        $this->assertSame('postgres', $logged[0]->properties['user']);
        $this->assertLessThanOrEqual(200, strlen((string) $logged[0]->properties['query']));
    }

    public function test_the_own_backend_of_the_request_is_refused(): void
    {
        $this->actAs('admin');
        config(['studio.connections.allow_superuser_kill' => true]);
        $own = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;

        $this->act($own, 'cancel')->assertStatus(422)->assertJsonPath('reason', 'own_backend');
        $this->act($own, 'terminate')->assertStatus(422)->assertJsonPath('reason', 'own_backend');
        $this->assertTrue($this->alive($own));
    }

    public function test_a_backend_that_is_not_a_client_is_refused(): void
    {
        $this->actAs('admin');
        config(['studio.connections.allow_superuser_kill' => true]);
        $row = DB::selectOne("select pid, backend_type from pg_stat_activity where backend_type <> 'client backend' and pid <> pg_backend_pid() order by pid limit 1");
        if ($row === null) {
            $this->markTestSkipped('This server shows no background process.');
        }

        $this->act((int) $row->pid, 'terminate')->assertStatus(422)->assertJsonPath('reason', 'non_client_backend');
        $this->act((int) $row->pid, 'cancel')->assertStatus(422)->assertJsonPath('reason', 'non_client_backend');
        $this->assertTrue($this->alive((int) $row->pid));
    }

    public function test_the_sessions_of_the_realtime_server_and_of_the_backups_are_protected(): void
    {
        $this->actAs('admin');
        config(['studio.connections.allow_superuser_kill' => true]);
        $realtime = $this->openBackend('realtime_phoenix');
        $backup = $this->openBackend('pgbackrest_companion');

        foreach ([$realtime, $backup] as $backend) {
            $this->act($backend['pid'], 'terminate')->assertStatus(422)->assertJsonPath('reason', 'protected_application');
            $this->assertTrue($this->alive($backend['pid']));
        }

        $listed = collect($this->read()->json('data.items'));
        $this->assertSame('protected_application', $listed->firstWhere('pid', $realtime['pid'])['protected_reason']);
    }

    public function test_a_superuser_session_is_refused_unless_the_config_allows_it(): void
    {
        $this->actAs('admin');
        $backend = $this->openBackend('conn_test_superuser');
        $isSuperuser = (bool) DB::selectOne('select rolsuper from pg_roles where rolname = current_user')->rolsuper;
        if (! $isSuperuser) {
            $this->markTestSkipped('The test role is not a superuser.');
        }

        config(['studio.connections.allow_superuser_kill' => false]);
        $this->act($backend['pid'], 'terminate')->assertStatus(422)->assertJsonPath('reason', 'superuser');
        $this->assertTrue($this->alive($backend['pid']));
        $this->assertSame('superuser', collect($this->read()->json('data.items'))->firstWhere('pid', $backend['pid'])['protected_reason']);

        config(['studio.connections.allow_superuser_kill' => true]);
        $this->act($backend['pid'], 'terminate')->assertOk();
        $this->assertTrue($this->waitUntilGone($backend['pid']));
    }

    public function test_an_unknown_pid_is_a_404(): void
    {
        $this->actAs('admin');

        $this->act(2147483000, 'cancel')->assertStatus(404)->assertJsonPath('reason', 'not_found');
        $this->send($this->device, 'POST', self::URL.'/abc/cancel')->assertNotFound();
        $this->act(4294967296, 'cancel')->assertStatus(404)->assertJsonPath('reason', 'not_found');
        $this->send($this->device, 'POST', self::URL.'/99999999999999999999/cancel')->assertNotFound();
    }

    public function test_the_other_sessions_of_the_api_are_protected(): void
    {
        $this->actAs('admin');
        config(['studio.connections.allow_superuser_kill' => true]);
        $worker = $this->openBackend((string) config('database.connections.pgsql.application_name'));

        $this->act($worker['pid'], 'terminate')->assertStatus(422)->assertJsonPath('reason', 'protected_application');
        $this->assertTrue($this->alive($worker['pid']));
    }

    public function test_an_invalid_protection_pattern_protects_every_session(): void
    {
        $this->actAs('admin');
        config([
            'studio.connections.allow_superuser_kill' => true,
            'studio.connections.protected_applications' => '/(unclosed/',
        ]);
        $backend = $this->openBackend('conn_test_bad_pattern');

        $this->act($backend['pid'], 'terminate')->assertStatus(422)->assertJsonPath('reason', 'protected_application');
        $this->assertTrue($this->alive($backend['pid']));
    }

    public function test_passwords_are_masked_in_the_query_texts(): void
    {
        $this->assertSame(
            "alter role app password *** valid until 'infinity'",
            DatabaseProbe::redact("alter role app password 'S3cr''et' valid until 'infinity'"),
        );
        $this->assertSame(
            "select dblink('host=db password=*** user=x', 'select 1')",
            DatabaseProbe::redact("select dblink('host=db password=hunter2 user=x', 'select 1')"),
        );
        $this->assertSame(
            "create user mapping for app server s options (user 'a', password ***)",
            DatabaseProbe::redact("create user mapping for app server s options (user 'a', password 'pw')"),
        );
        $this->assertSame(
            'select "password" from users where id = 1; delete from password_reset_tokens',
            DatabaseProbe::redact('select "password" from users where id = 1; delete from password_reset_tokens'),
        );
        $this->assertNull(DatabaseProbe::redact(null));
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }

    /**
     * @param  array<string, string>  $query
     */
    private function read(array $query = []): TestResponse
    {
        return $this->send($this->device, 'GET', self::URL.($query === [] ? '' : '?'.http_build_query($query)));
    }

    private function act(int $pid, string $action): TestResponse
    {
        return $this->send($this->device, 'POST', self::URL.'/'.$pid.'/'.$action);
    }

    /**
     * A second connection to the test database, named `$application`.
     *
     * @return array{pdo: PDO, pid: int}
     */
    private function openBackend(string $application): array
    {
        $config = (array) config('database.connections.pgsql');
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
            (string) $config['username'],
            (string) $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $pdo->exec("set application_name = '{$application}'");
        $pid = (int) $pdo->query('select pg_backend_pid()')->fetchColumn();
        $this->backends[] = $pdo;

        return ['pdo' => $pdo, 'pid' => $pid];
    }

    private function alive(int $pid): bool
    {
        // The view is a snapshot until the end of the (test) transaction.
        DB::select('select pg_stat_clear_snapshot()');

        return DB::selectOne('select count(*) as n from pg_stat_activity where pid = ?', [$pid])->n > 0;
    }

    private function waitUntilGone(int $pid): bool
    {
        for ($attempt = 0; $attempt < 40; $attempt++) {
            if (! $this->alive($pid)) {
                return true;
            }
            usleep(50_000);
        }

        return false;
    }
}
