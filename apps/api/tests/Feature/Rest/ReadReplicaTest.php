<?php

declare(strict_types=1);

namespace Tests\Feature\Rest;

use App\Models\Category;
use App\Models\User;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PDO;
use PDOException;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Rest\Replica\ReadReplica;
use SupabaseLaravel\Rls\Facades\Rls;
use Tests\Feature\GraphQL\GraphQLTestCase;

/**
 * `rest.read_connection`: the safe reads of /rest/v1 and of /graphql/v1 go
 * to the read replica, everything else stays on the primary.
 *
 * There is no replica here: `replica` is a second connection to the same
 * database, so another PostgreSQL session. The routing is proved by the
 * connection that ran the statement, and by what that session can see: the
 * test runs in a transaction of the primary that the other session does not
 * see, so a row created by the test is "primary only", while the fixtures
 * written (committed) through the `fixtures` connection are seen by both.
 * Left alone, the `replica` session is the owner of the tables and reads
 * every row: what Row Level Security hides there, the mirrored role and
 * claims hide.
 */
class ReadReplicaTest extends GraphQLTestCase
{
    /** The Data API's read of a table: its key is always the last order term. */
    private const CATEGORIES = '"categories"."id" asc';

    private const USERS = '"users"."id" asc';

    /** @var array<string, list<string>> statements by connection */
    private array $statements = [];

    /** @var list<string> cache keys of the Data API looked up */
    private array $cacheReads = [];

    /** @var list<string> cache keys of the Data API written */
    private array $cacheWrites = [];

    /** @var list<int> accounts both sessions see, not yet handed out */
    private array $accounts = [];

    /**
     * Runs once the transaction of the test is open and before the base
     * class creates a policy in it: that statement locks `countries` until
     * the rollback, and a later insert into `users` from another session
     * would wait for it (foreign key). So the committed fixtures are
     * written here.
     */
    protected function afterRefreshingDatabase(): void
    {
        $primary = config('database.connections.pgsql');
        config([
            'database.connections.replica' => $primary,
            'database.connections.fixtures' => $primary,
        ]);

        // Rows a killed run left behind, then this run's: after the
        // transaction of the test was rolled back (it may hold their locks).
        $this->sweep();
        $this->beforeApplicationDestroyed(function (): void {
            $this->sweep();
            DB::purge('fixtures');
            DB::purge('replica');
        });

        $fixtures = DB::connection('fixtures');
        $fixtures->table('categories')->insert([
            'name' => 'Replica Alpha',
            'slug' => 'replica-alpha-'.Str::lower(Str::random(8)),
            'order' => 901,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach (range(1, 3) as $ignored) {
            $token = Str::lower(Str::random(12));
            $this->accounts[] = (int) $fixtures->table('users')->insertGetId([
                'first_name' => 'Replica',
                'last_name' => 'Fixture',
                'email' => "replica-fixture-{$token}@example.test",
                'slug' => "replica-fixture-{$token}",
                'email_verified_at' => now(),
                'is_blocked' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['rest.read_connection' => 'replica', 'app.debug' => false]);

        DB::listen(function (QueryExecuted $query): void {
            $this->statements[$query->connectionName][] = $query->sql;
        });
        Event::listen([CacheHit::class, CacheMissed::class], function (CacheHit|CacheMissed $event): void {
            if (str_starts_with($event->key, 'rest:')) {
                $this->cacheReads[] = $event->key;
            }
        });
        Event::listen(KeyWritten::class, function (KeyWritten $event): void {
            if (str_starts_with($event->key, 'rest:')) {
                $this->cacheWrites[] = $event->key;
            }
        });
    }

    public function test_a_get_is_read_from_the_replica(): void
    {
        $this->actingAsUser('admin');
        Category::create(['name' => 'Primary Only', 'order' => 902]);

        $names = $this->column($this->rest('GET', 'categories?select=name&order=name')->assertOk(), 'name');

        $this->assertContains('Replica Alpha', $names);
        $this->assertNotContains('Primary Only', $names);
        $this->assertTrue($this->ranOn('replica', self::CATEGORIES));
        $this->assertFalse($this->ranOn('pgsql', self::CATEGORIES));
        // One look at the cache: is the replica down, did the caller just write.
        $this->assertCount(2, $this->cacheReads);
        $this->assertSame([], $this->cacheWrites);

        $this->forget();
        $this->rest('HEAD', 'categories?select=name', null, ['Prefer' => 'count=exact'])->assertOk();
        $this->assertTrue($this->ranOn('replica', self::CATEGORIES));
        $this->assertFalse($this->ranOn('pgsql', self::CATEGORIES));
    }

    public function test_writes_stay_on_the_primary_with_the_rows_they_return(): void
    {
        $this->actingAsUser('admin');

        $this->rest('POST', 'categories?select=name', ['name' => 'Replica Beta'], ['Prefer' => 'return=representation'])
            ->assertCreated()
            ->assertExactJson([['name' => 'Replica Beta']]);
        $id = Category::query()->where('name', 'Replica Beta')->value('id');

        $this->rest('PATCH', "categories?id=eq.{$id}&select=name", ['name' => 'Replica Gamma'], ['Prefer' => 'return=representation'])
            ->assertOk()
            ->assertExactJson([['name' => 'Replica Gamma']]);
        $this->rest('DELETE', "categories?id=eq.{$id}&select=name", null, ['Prefer' => 'return=representation'])
            ->assertOk()
            ->assertExactJson([['name' => 'Replica Gamma']]);

        $this->assertTrue($this->ranOn('pgsql', self::CATEGORIES));
        $this->assertSame([], $this->statements['replica'] ?? []);
        // Each writing request remembers its caller once, and asks nothing.
        $this->assertCount(3, $this->cacheWrites);
        $this->assertSame([], $this->cacheReads);
    }

    public function test_after_a_write_the_caller_reads_from_the_primary_until_the_delay_passes(): void
    {
        $writer = $this->actingAsUser('admin');

        $this->rest('POST', 'categories', ['name' => 'Replica Beta'])->assertCreated();

        // The writer sees the row just written: it is only on the primary.
        $this->forget();
        $this->assertContains('Replica Beta', $this->column($this->rest('GET', 'categories?select=name')->assertOk(), 'name'));
        $this->assertTrue($this->ranOn('pgsql', self::CATEGORIES));
        $this->assertSame([], $this->statements['replica'] ?? []);

        // Another caller is not concerned.
        Sanctum::actingAs($this->makeUser('admin'), ['*'], 'sanctum');
        $this->forget();
        $names = $this->column($this->rest('GET', 'categories?select=name')->assertOk(), 'name');
        $this->assertContains('Replica Alpha', $names);
        $this->assertNotContains('Replica Beta', $names);
        $this->assertTrue($this->ranOn('replica', self::CATEGORIES));

        // Before the delay: still the primary. After: the replica again.
        Sanctum::actingAs($writer, ['*'], 'sanctum');
        $this->travel(4)->seconds();
        $this->forget();
        $this->rest('GET', 'categories?select=name')->assertOk();
        $this->assertFalse($this->ranOn('replica', self::CATEGORIES));

        $this->travel(2)->seconds();
        $this->forget();
        $this->assertNotContains('Replica Beta', $this->column($this->rest('GET', 'categories?select=name')->assertOk(), 'name'));
        $this->assertTrue($this->ranOn('replica', self::CATEGORIES));
        $this->assertFalse($this->ranOn('pgsql', self::CATEGORIES));
    }

    public function test_the_delay_can_be_turned_off(): void
    {
        config(['rest.read_primary_after_write_seconds' => 0]);
        $this->actingAsUser('admin');

        $this->rest('POST', 'categories', ['name' => 'Replica Beta'])->assertCreated();
        $this->assertSame([], $this->cacheWrites);

        $this->rest('GET', 'categories?select=name')->assertOk();
        $this->assertTrue($this->ranOn('replica', self::CATEGORIES));
    }

    public function test_a_caller_opts_out_with_the_prefer_header(): void
    {
        $this->actingAsUser('admin');
        Category::create(['name' => 'Primary Only', 'order' => 902]);

        $response = $this->rest('GET', 'categories?select=name', null, ['Prefer' => 'count=exact, read=primary'])->assertOk();

        $this->assertContains('Primary Only', $this->column($response, 'name'));
        $this->assertTrue($this->ranOn('pgsql', self::CATEGORIES));
        $this->assertSame([], $this->statements['replica'] ?? []);
        $this->assertSame([], $this->cacheReads);
    }

    public function test_without_a_read_connection_nothing_changes(): void
    {
        config(['rest.read_connection' => null]);
        $this->actingAsUser('admin');
        Category::create(['name' => 'Primary Only', 'order' => 902]);

        $this->assertContains('Primary Only', $this->column($this->rest('GET', 'categories?select=name')->assertOk(), 'name'));
        $this->rest('POST', 'categories', ['name' => 'Replica Beta'])->assertCreated();
        $this->data('{ categoriesCollection { nodes { name } } }');

        $this->assertTrue($this->ranOn('pgsql', self::CATEGORIES));
        $this->assertArrayNotHasKey('replica', DB::getConnections());
        $this->assertSame([], $this->cacheReads);
        $this->assertSame([], $this->cacheWrites);

        // An empty REST_READ_CONNECTION is no connection either.
        config(['rest.read_connection' => '']);
        $this->rest('GET', 'categories?select=name')->assertOk();
        $this->assertArrayNotHasKey('replica', DB::getConnections());
    }

    public function test_a_replica_that_does_not_answer_gives_the_read_to_the_primary_and_is_skipped_afterwards(): void
    {
        config([
            'database.connections.replica.host' => '127.0.0.1',
            'database.connections.replica.port' => '1',
            'database.connections.replica.options' => [PDO::ATTR_TIMEOUT => 1],
        ]);
        Log::spy();
        $this->actingAsUser('admin');
        Category::create(['name' => 'Primary Only', 'order' => 902]);

        $this->assertContains('Primary Only', $this->column($this->rest('GET', 'categories?select=name')->assertOk(), 'name'));
        $this->assertTrue($this->ranOn('pgsql', self::CATEGORIES));
        $this->assertTrue(Cache::has(ReadReplica::DOWN_KEY));
        $this->assertArrayNotHasKey('replica', DB::getConnections());

        // Skipped: no new attempt, no new warning.
        $this->assertContains('Primary Only', $this->column($this->rest('GET', 'categories?select=name')->assertOk(), 'name'));
        $this->data('{ categoriesCollection { nodes { name } } }');
        $this->assertArrayNotHasKey('replica', DB::getConnections());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'read connection [replica]'))->once();

        // 30 seconds later it is tried again (and warned about again).
        $this->travel(ReadReplica::DOWN_SECONDS + 1)->seconds();
        $this->rest('GET', 'categories?select=name')->assertOk();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'read connection [replica]'))->twice();
    }

    public function test_a_read_connection_that_is_not_configured_never_fails_a_request(): void
    {
        config(['rest.read_connection' => 'nowhere']);
        $this->actingAsUser('admin');
        Category::create(['name' => 'Primary Only', 'order' => 902]);

        $this->assertContains('Primary Only', $this->column($this->rest('GET', 'categories?select=name')->assertOk(), 'name'));
        $this->assertTrue(Cache::has(ReadReplica::DOWN_KEY));
    }

    public function test_only_a_failure_of_the_replica_itself_falls_back(): void
    {
        $replica = app(ReadReplica::class);
        $failure = fn (string $connection, string $message, ?string $state = null): QueryException => new QueryException(
            $connection,
            'select 1',
            [],
            tap(new PDOException($message), function (PDOException $exception) use ($state, $message): void {
                $exception->errorInfo = $state === null ? null : [$state, 7, $message];
            }),
        );

        $this->assertTrue($replica->isReplicaFailure('replica', new PDOException('SQLSTATE[08006] [7] connection to server at "10.0.0.9", port 5432 failed: timeout expired')));
        $this->assertTrue($replica->isReplicaFailure('replica', $failure('replica', 'SQLSTATE[25006]: Read only sql transaction: 7 ERROR:  cannot execute INSERT in a read-only transaction', '25006')));
        $this->assertTrue($replica->isReplicaFailure('replica', $failure('replica', 'SQLSTATE[40001]: Serialization failure: 7 ERROR:  canceling statement due to conflict with recovery', '40001')));
        $this->assertTrue($replica->isReplicaFailure('replica', $failure('replica', 'SQLSTATE[57P03]: Cannot connect now: 7 FATAL:  the database system is starting up', '57P03')));
        $this->assertTrue($replica->isReplicaFailure('replica', $failure('replica', 'SQLSTATE[HY000]: General error: 7 server closed the connection unexpectedly')));

        // The answer of the database, not a failure of the replica.
        $this->assertFalse($replica->isReplicaFailure('replica', $failure('replica', 'SQLSTATE[42501]: Insufficient privilege: 7 ERROR:  permission denied for table users', '42501')));
        $this->assertFalse($replica->isReplicaFailure('replica', $failure('replica', 'SQLSTATE[40001]: Serialization failure: 7 ERROR:  could not serialize access', '40001')));
        // A statement of the primary that failed during the read.
        $this->assertFalse($replica->isReplicaFailure('replica', $failure('pgsql', 'SQLSTATE[08006] [7] server closed the connection unexpectedly', '08006')));
        $this->assertFalse($replica->isReplicaFailure('replica', new \RuntimeException('read-only transaction')));
    }

    public function test_the_debug_header_says_where_the_request_was_read(): void
    {
        $this->actingAsUser('admin');

        $this->rest('GET', 'categories?select=name')->assertOk()->assertHeaderMissing(ReadReplica::HEADER);
        $this->graphql('{ categoriesCollection { nodes { name } } }')->assertOk()->assertHeaderMissing(ReadReplica::HEADER);

        config(['app.debug' => true]);

        $this->rest('GET', 'categories?select=name')->assertOk()->assertHeader(ReadReplica::HEADER, 'replica');
        $this->rest('GET', 'categories?select=name', null, ['Prefer' => 'read=primary'])->assertOk()->assertHeader(ReadReplica::HEADER, 'primary');
        $this->graphql('{ categoriesCollection { nodes { name } } }')->assertOk()->assertHeader(ReadReplica::HEADER, 'replica');
        $this->rest('POST', 'categories', ['name' => 'Replica Beta'])->assertCreated()->assertHeader(ReadReplica::HEADER, 'primary');
        $this->rest('GET', 'categories?select=name')->assertOk()->assertHeader(ReadReplica::HEADER, 'primary');
    }

    public function test_row_level_security_applies_on_the_replica_for_rest(): void
    {
        $member = $this->committedUser('user');
        $other = $this->committedUser('user');
        $ids = [$member->id, $other->id];

        // The session of the replica, left alone, reads both accounts.
        $this->assertSame(2, DB::connection('replica')->table('users')->whereIn('id', $ids)->count());

        Sanctum::actingAs($member, ['*'], 'sanctum');
        $this->forget();

        // Same answers as RestRowLevelSecurityTest, read from the replica.
        $this->rest('GET', 'directory?select=id&order=id')->assertOk()->assertExactJson([['id' => $member->id]]);
        $this->rest('GET', "directory?select=id,email&id=eq.{$other->id}")->assertOk()->assertExactJson([]);
        $this->rest('GET', "directory?select=id&email=eq.{$other->email}")->assertOk()->assertExactJson([]);
        $this->rest('GET', 'directory?select=id', null, ['Prefer' => 'count=exact'])->assertOk()->assertHeader('Content-Range', '0-0/1');

        $this->assertTrue($this->ranOn('replica', self::USERS));
        $this->assertFalse($this->ranOn('pgsql', self::USERS));
        $this->assertTrue($this->ranOn('replica', 'SET LOCAL ROLE "authenticated"'));
        $this->assertFalse($this->ranOn('replica', 'RESET ROLE'));

        // The claims travel too: an administrator is one on the replica.
        Sanctum::actingAs($this->committedUser('admin'), ['*'], 'sanctum');
        $this->forget();
        $this->assertSame($ids, $this->column($this->rest('GET', 'directory?select=id&order=id&id=in.('.implode(',', $ids).')')->assertOk(), 'id'));
        $this->assertTrue($this->ranOn('replica', self::USERS));
        $this->assertFalse($this->ranOn('pgsql', self::USERS));
    }

    /**
     * The public table of the fixtures cannot be read from the other
     * session here (the base class creates its policy in the transaction of
     * the test, which locks the table), so the mirroring is asked directly.
     */
    public function test_an_anonymous_caller_is_anonymous_on_the_replica(): void
    {
        $replica = DB::connection('replica');
        $whoAmI = fn (): object => app(ReadReplica::class)->run($replica, fn (): object => $replica->selectOne(
            "select current_user as role, current_setting('request.jwt.claims', true) as claims",
        ));

        $anonymous = Rls::asAnonymous($whoAmI);
        $this->assertSame('anon', $anonymous->role);
        $this->assertSame('anon', json_decode((string) $anonymous->claims, true)['role']);

        $member = $this->committedUser('user');
        $authenticated = Rls::asUser($member, $whoAmI);
        $this->assertSame('authenticated', $authenticated->role);
        $this->assertSame((string) $member->id, (string) json_decode((string) $authenticated->claims, true)['sub']);

        // Outside of a context: the connection's own role, and nothing left behind.
        $this->assertSame($replica->selectOne('select current_user as role')->role, $whoAmI()->role);
        $this->assertSame(0, $replica->transactionLevel());

        // Not a public table: refused before any read, as on the primary.
        $this->forget();
        $this->rest('GET', 'directory?select=id')->assertStatus(401);
        $this->assertSame([], $this->statements['replica'] ?? []);
    }

    public function test_graphql_queries_are_read_from_the_replica_under_row_level_security(): void
    {
        $member = $this->committedUser('user');
        $other = $this->committedUser('user');
        Sanctum::actingAs($member, ['*'], 'sanctum');
        $this->forget();

        $data = $this->data('query ($other: BigInt!, $email: String!) {
            all: directoryCollection(orderBy: [{id: AscNullsLast}]) { totalCount nodes { id } }
            byEmail: directoryCollection(filter: {email: {eq: $email}}) { totalCount nodes { id } }
            byPk: directoryByPk(id: $other) { id email }
        }', ['other' => $other->id, 'email' => $other->email]);

        $this->assertSame(['totalCount' => 1, 'nodes' => [['id' => (string) $member->id]]], $data['all']);
        $this->assertSame(['totalCount' => 0, 'nodes' => []], $data['byEmail']);
        $this->assertNull($data['byPk']);
        $this->assertTrue($this->ranOn('replica', self::USERS));
        $this->assertFalse($this->ranOn('pgsql', self::USERS));
        $this->assertTrue($this->ranOn('replica', 'SET LOCAL ROLE "authenticated"'));
        // Asked once for the whole request, whatever the number of fields.
        $this->assertCount(2, $this->cacheReads);
    }

    public function test_a_graphql_mutation_and_the_rows_it_returns_stay_on_the_primary(): void
    {
        $member = $this->committedUser('user');
        $other = $this->committedUser('user');
        Sanctum::actingAs($member, ['*'], 'sanctum');
        $this->forget();

        $data = $this->data('mutation ($me: BigInt!) {
            updateDirectoryCollection(set: {first_name: "Mine"}, filter: {id: {eq: $me}}) { affectedCount records { id first_name } }
        }', ['me' => $member->id]);

        $this->assertSame(['affectedCount' => 1, 'records' => [['id' => (string) $member->id, 'first_name' => 'Mine']]], $data['updateDirectoryCollection']);
        $this->assertTrue($this->ranOn('pgsql', self::USERS));
        $this->assertSame([], $this->statements['replica'] ?? []);
        $this->assertCount(1, $this->cacheWrites);

        // The member reads their write (the replica still has the old name)...
        $this->forget();
        $data = $this->data('query ($me: BigInt!) { directoryByPk(id: $me) { first_name } }', ['me' => $member->id]);
        $this->assertSame('Mine', $data['directoryByPk']['first_name']);
        $this->assertSame([], $this->statements['replica'] ?? []);

        // ...while another caller's query goes to the replica.
        Sanctum::actingAs($other, ['*'], 'sanctum');
        $this->forget();
        $data = $this->data('{ directoryCollection { nodes { id first_name } } }');
        $this->assertSame([['id' => (string) $other->id, 'first_name' => 'Replica']], $data['directoryCollection']['nodes']);
        $this->assertTrue($this->ranOn('replica', self::USERS));
        $this->assertFalse($this->ranOn('pgsql', self::USERS));
    }

    private function ranOn(string $connection, string $needle): bool
    {
        foreach ($this->statements[$connection] ?? [] as $sql) {
            if (str_contains($sql, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function forget(): void
    {
        $this->statements = [];
        $this->cacheReads = [];
        $this->cacheWrites = [];
    }

    /**
     * An account both sessions see (committed), with its role given in the
     * transaction of the test: the claims are built by the application.
     */
    private function committedUser(string $role): User
    {
        $user = User::query()->findOrFail(array_shift($this->accounts));
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function sweep(): void
    {
        $fixtures = DB::connection('fixtures');
        $fixtures->table('users')->where('email', 'like', 'replica-fixture-%')->delete();
        $fixtures->table('categories')->where('name', 'like', 'Replica %')->delete();
    }
}
