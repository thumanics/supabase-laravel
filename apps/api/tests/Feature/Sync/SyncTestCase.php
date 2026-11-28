<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use App\Models\Category;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Orion\Http\Requests\Request as OrionRequest;
use Orion\Http\Resources\Resource as OrionResource;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Sync\Journal\Epoch;
use SupabaseLaravel\Sync\Schema\JournalSchema;
use SupabaseLaravel\Sync\Support\Cursor;
use Tests\TestCase;

/**
 * Base of the synchronisation tests.
 *
 * These tests COMMIT: the journal only delivers the entries of finished
 * transactions, and the test's own wrapping transaction would hold the
 * boundary back (and two connections must commit independently). So there is
 * no wrapping transaction; the schema is still migrated once per run by
 * RefreshDatabase, and every test cleans up what it wrote.
 *
 * `offline_notes` (owner policy, a hidden column) is the table the RLS
 * assertions run on; it is created and dropped around each test.
 */
abstract class SyncTestCase extends TestCase
{
    use RefreshDatabase;

    public const NOTES = 'offline_notes';

    public const LOCKED = 'offline_locked';

    public const ITEMS = 'offline_items';

    /** @var list<int> */
    private array $userIds = [];

    /** @var array<string, int> highest `id` of every integer keyed table when the test started */
    private array $keysBefore = [];

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';
        $app->booting(function () use ($app): void {
            $app['config']->set('rest.resources.'.self::NOTES, [
                'model' => Note::class,
                'policy' => NotePolicy::class,
                'request' => OrionRequest::class,
                'resource' => OrionResource::class,
                'filterable' => ['id', 'owner_id', 'title'],
                'sortable' => ['id'],
            ]);
            $app['config']->set('rest.resources.'.self::LOCKED, [
                'model' => Locked::class,
                'policy' => LockedPolicy::class,
                'request' => OrionRequest::class,
                'resource' => OrionResource::class,
                'filterable' => ['id'],
                'sortable' => ['id'],
            ]);
            $app['config']->set('rest.resources.'.self::ITEMS, [
                'model' => Item::class,
                'policy' => ItemPolicy::class,
                'request' => OrionRequest::class,
                'resource' => OrionResource::class,
                'filterable' => ['id', 'owner_id', 'name'],
                'sortable' => ['id'],
            ]);
            $app['config']->set('sync.tables', [...$app['config']->get('sync.tables'), self::NOTES, self::LOCKED, self::ITEMS]);
            // The notes accept pushed updates, but not of `owner_id` (writable for the model, not for the push).
            $app['config']->set('sync.push.tables.'.self::NOTES, ['columns' => ['title', 'secret'], 'last_write_wins' => false, 'operations' => ['update', 'delete']]);
            // The one table with a UUID key: everything is allowed, the owner policy of the database decides.
            $app['config']->set('sync.push.tables.'.self::ITEMS, ['columns' => ['name', 'owner_id'], 'last_write_wins' => false, 'operations' => ['update', 'insert', 'delete']]);
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    /** No wrapping transaction: see the class comment. */
    public function beginDatabaseTransaction(): void {}

    protected function setUp(): void
    {
        parent::setUp();

        $this->keysBefore = $this->highestKeys();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $primary = config('database.connections.pgsql');
        config(['database.connections.writer_a' => $primary, 'database.connections.writer_b' => $primary]);

        Schema::dropIfExists(self::NOTES);
        Schema::create(self::NOTES, function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('title');
            $table->string('secret')->nullable();

            $table->enableRowLevelSecurity();
            $table->grantTo(['anon', 'authenticated']);
            $table->policy('offline_notes_owner')
                ->for('all')
                ->to('authenticated')
                ->usingAndCheck('(select auth.uid()) = owner_id');
        });
        Schema::dropIfExists(self::ITEMS);
        Schema::create(self::ITEMS, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('owner_id');
            $table->string('name', 50);
            $table->timestamps();
            $table->softDeletes();

            $table->enableRowLevelSecurity();
            $table->grantTo(['anon', 'authenticated']);
            $table->policy('offline_items_owner')
                ->for('all')
                ->to('authenticated')
                ->usingAndCheck('(select auth.uid()) = owner_id');
        });
        Schema::dropIfExists(self::LOCKED);
        Schema::create(self::LOCKED, function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->grantTo(['anon', 'authenticated']);
        });
        app(JournalSchema::class)->install(self::NOTES);
        app(JournalSchema::class)->install(self::LOCKED);
        app(JournalSchema::class)->install(self::ITEMS);

        $this->resetJournal();
    }

    protected function tearDown(): void
    {
        DB::purge('writer_a');
        DB::purge('writer_b');

        // Whatever the test left open on the main connection.
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        Schema::dropIfExists(self::NOTES);
        Schema::dropIfExists(self::LOCKED);
        Schema::dropIfExists(self::ITEMS);
        if ($this->userIds !== []) {
            DB::table('model_has_roles')->where('model_type', (new User)->getMorphClass())->whereIn('model_id', $this->userIds)->delete();
        }
        $this->removeCommittedRows();
        $this->resetJournal();

        parent::tearDown();
    }

    /**
     * The tables with an integer `id` key, schema qualified and quoted.
     * Read again each time: the tests create and drop tables.
     *
     * @return list<string>
     */
    private function integerKeyedTables(): array
    {
        return array_map(fn (object $row): string => (string) $row->name, DB::select(<<<'SQL'
            select format('%I.%I', n.nspname, c.relname) as name
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace
            join pg_attribute a on a.attrelid = c.oid and a.attname = 'id' and not a.attisdropped
            where c.relkind in ('r', 'p') and not c.relispartition
              and n.nspname not in ('pg_catalog', 'information_schema') and n.nspname not like 'pg\_%'
              and a.atttypid in ('int2'::regtype, 'int4'::regtype, 'int8'::regtype)
              and c.relname <> 'migrations'
            order by 1
            SQL));
    }

    /**
     * The highest `id` of every integer keyed table (0 for an empty one).
     *
     * @return array<string, int>
     */
    private function highestKeys(): array
    {
        $tables = $this->integerKeyedTables();
        if ($tables === []) {
            return [];
        }

        $columns = array_map(fn (string $table, int $i): string => "(select coalesce(max(id), 0) from {$table}) as k{$i}", $tables, array_keys($tables));
        $row = array_values((array) DB::selectOne('select '.implode(', ', $columns)));

        return array_combine($tables, array_map('intval', $row));
    }

    /**
     * Deletes every row inserted since setUp(), whatever inserted it: the test, a
     * controller, an observer, a listener (the menu and the fallback category
     * a module creates, an activity log entry, a token, a job status...).
     *
     * The tests commit, so nothing else removes them, and a row left here shows up
     * in the next test of the run (a REST listing counting the categories, for one).
     * Raw deletes: an Eloquent delete would fire observers that write new rows.
     * A row that still references one being deleted is retried on the next pass.
     */
    private function removeCommittedRows(): void
    {
        $pending = [];
        foreach ($this->highestKeys() as $table => $highest) {
            $before = $this->keysBefore[$table] ?? 0;
            if ($highest > $before) {
                $pending[$table] = $before;
            }
        }

        for ($pass = 0; $pending !== []; $pass++) {
            $blocked = [];
            $last = null;
            foreach ($pending as $table => $before) {
                try {
                    DB::delete("delete from {$table} where id > ?", [$before]);
                } catch (QueryException $e) {
                    if ($e->getCode() !== '23503' || $pass >= 10) {
                        throw $e;
                    }
                    $blocked[$table] = $before;
                    $last = $e;
                }
            }
            if ($last !== null && count($blocked) === count($pending)) {
                throw $last;
            }
            $pending = $blocked;
        }

        // Keyed by uuid: the notifications of the users just removed.
        DB::table('notifications')
            ->where('notifiable_type', (new User)->getMorphClass())
            ->whereNotIn('notifiable_id', DB::table('users')->select('id'))
            ->delete();
    }

    /** Empties the journal and forgets any prune mark. */
    protected function resetJournal(): void
    {
        DB::statement('truncate table sync_changes restart identity');
        DB::statement('truncate table sync_mutations');
        DB::statement('truncate table sync_id_blocks');
        DB::table('sync_meta')->where('key', 'pruned_through')->delete();
    }

    protected function makeUser(string $role = 'user'): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->userIds[] = $user->id;

        return $user;
    }

    protected function actingAsUser(string $role = 'admin'): User
    {
        $user = $this->makeUser($role);
        Sanctum::actingAs($user, ['*'], 'sanctum');

        return $user;
    }

    protected function category(string $name): Category
    {
        return Category::create(['name' => 'sync-test-'.$name, 'order' => 900]);
    }

    /**
     * @return list<object>
     */
    protected function journal(?string $table = null): array
    {
        $query = DB::table('sync_changes')->orderBy('seq');
        if ($table !== null) {
            $query->where('table_name', $table);
        }

        return $query->get()->all();
    }

    protected function pull(string $tables, ?string $cursor = null, ?int $limit = null): TestResponse
    {
        $query = ['tables' => $tables];
        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }
        if ($limit !== null) {
            $query['limit'] = $limit;
        }

        return $this->getJson('/sync/v1/pull?'.http_build_query($query));
    }

    /**
     * A correctly signed cursor at a position of the test's choosing, issued to `$caller`.
     *
     * @param  string  $tables  comma separated, as in the request
     */
    protected function forge(string $tables, int $xid, int $seq, User $caller): string
    {
        $list = explode(',', $tables);
        sort($list);

        return Cursor::change(app(Epoch::class)->current(), Cursor::hashOf($list), $xid, $seq)->encode('user:'.$caller->getAuthIdentifier());
    }

    /**
     * Pulls pages until `has_more` is false and returns the cursor to resume from.
     *
     * @param  array<string, list<mixed>>  $collected  upserts by table, filled in
     */
    protected function drain(string $tables, ?string $cursor, array &$collected = [], int $limit = 50): string
    {
        for ($i = 0; $i < 100; $i++) {
            $response = $this->pull($tables, $cursor, $limit)->assertOk();
            foreach ($response->json('tables') as $table => $part) {
                $collected[$table] = [...($collected[$table] ?? []), ...$part['upserts']];
            }
            $cursor = $response->json('next_cursor');
            if (! $response->json('has_more')) {
                return $cursor;
            }
        }

        $this->fail('The pull never ended.');
    }
}
