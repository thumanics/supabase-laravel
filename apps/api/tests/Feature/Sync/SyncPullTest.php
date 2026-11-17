<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SupabaseLaravel\Sync\Schema\JournalSchema;

/**
 * GET /sync/v1/pull: snapshot, incremental changes, tombstones, the
 * commit-order guarantee, resync, limits.
 */
class SyncPullTest extends SyncTestCase
{
    public function test_a_snapshot_is_paged_and_matches_the_data_api(): void
    {
        $this->actingAsUser();
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            $this->category($name);
        }

        $pages = 0;
        $collected = [];
        $cursor = null;
        do {
            $response = $this->pull('categories', $cursor, 2)->assertOk();
            $pages++;
            foreach ($response->json('tables.categories.upserts') as $row) {
                $collected[$row['id']] = $row;
            }
            $cursor = $response->json('next_cursor');
        } while ($response->json('has_more'));

        $this->assertGreaterThanOrEqual(3, $pages);
        $rest = collect($this->getJson('/rest/v1/categories')->assertOk()->json())->keyBy('id')->all();
        $this->assertEquals($rest, $collected);
        $this->assertSame('id', $response->json('tables.categories.primary_key'));
    }

    public function test_incremental_pull_returns_upserts_and_tombstones(): void
    {
        $this->actingAsUser();
        $keep = $this->category('keep');
        $drop = $this->category('drop');
        $cursor = $this->drain('categories', null);

        $keep->update(['name' => 'sync-test-keep-renamed']);
        $drop->delete();
        $fresh = $this->category('fresh');

        $response = $this->pull('categories', $cursor)->assertOk();

        $this->assertFalse($response->json('has_more'));
        $this->assertSame('changes', $response->json('mode'));
        $names = array_column($response->json('tables.categories.upserts'), 'name', 'id');
        $this->assertSame('sync-test-keep-renamed', $names[$keep->id]);
        $this->assertSame('sync-test-fresh', $names[$fresh->id]);
        $this->assertSame([(string) $drop->id], $response->json('tables.categories.deleted'));
        $this->assertSame([], $response->json('tables.categories.removed'));

        // Nothing new: nothing comes back, and the cursor does not go backwards.
        $again = $this->pull('categories', $response->json('next_cursor'))->assertOk();
        $this->assertSame([], $again->json('tables.categories.upserts'));
        $this->assertSame([], $again->json('tables.categories.deleted'));
    }

    public function test_a_row_is_reported_once_with_its_last_state(): void
    {
        $this->actingAsUser();
        $cursor = $this->drain('categories', null);

        $category = $this->category('flip');
        $category->update(['name' => 'sync-test-flip-2']);
        $category->update(['name' => 'sync-test-flip-3']);

        $response = $this->pull('categories', $cursor)->assertOk();
        $rows = array_values(array_filter($response->json('tables.categories.upserts'), fn (array $row): bool => $row['id'] === $category->id));
        $this->assertCount(1, $rows);
        $this->assertSame('sync-test-flip-3', $rows[0]['name']);
    }

    public function test_incremental_pages_are_bounded_and_resume_where_they_stopped(): void
    {
        $this->actingAsUser();
        $cursor = $this->drain('categories', null);
        $ids = [];
        foreach (range(1, 5) as $n) {
            $ids[] = $this->category("page-{$n}")->id;
        }

        $first = $this->pull('categories', $cursor, 2)->assertOk();
        $this->assertTrue($first->json('has_more'));
        $this->assertCount(2, $first->json('tables.categories.upserts'));

        $collected = [];
        $this->drain('categories', $cursor, $collected, 2);
        $this->assertEqualsCanonicalizing($ids, array_column($collected['categories'], 'id'));
    }

    public function test_a_change_during_the_snapshot_is_replayed_and_nothing_is_lost(): void
    {
        $user = $this->actingAsUser('user');
        foreach ([1, 2, 3] as $id) {
            DB::table(self::NOTES)->insert(['id' => $id, 'owner_id' => $user->id, 'title' => "n{$id}"]);
        }

        // Page 1 of the snapshot holds note 1 only.
        $first = $this->pull(self::NOTES, null, 1)->assertOk();
        $this->assertSame([1], array_column($first->json('tables.'.self::NOTES.'.upserts'), 'id'));

        // While the client is mid-snapshot: the delivered row changes, a later one goes, a new one arrives.
        DB::table(self::NOTES)->where('id', 1)->update(['title' => 'changed']);
        DB::table(self::NOTES)->where('id', 2)->delete();
        DB::table(self::NOTES)->insert(['id' => 4, 'owner_id' => $user->id, 'title' => 'n4']);

        $state = [1 => 'n1'];
        $sweep = false;
        $cursor = $first->json('next_cursor');
        for ($i = 0; $i < 20; $i++) {
            $response = $this->pull(self::NOTES, $cursor, 1)->assertOk();
            $part = $response->json('tables.'.self::NOTES);
            foreach ($part['upserts'] as $row) {
                $state[$row['id']] = $row['title'];
            }
            $sweep = $sweep || $part['sweep'];
            $cursor = $response->json('next_cursor');
            if (! $response->json('has_more')) {
                break;
            }
        }

        // A row-scoped table only says that a sweep is due: the client asks the Data API which of its keys remain.
        $this->assertTrue($sweep);
        $remaining = array_column($this->getJson('/rest/v1/'.self::NOTES.'?select=id&id=in.('.implode(',', array_keys($state)).')')->assertOk()->json(), 'id');
        $state = array_intersect_key($state, array_flip($remaining));

        $expected = DB::table(self::NOTES)->orderBy('id')->pluck('title', 'id')->all();
        ksort($state);
        $this->assertSame($expected, $state);
        $this->assertSame([1 => 'changed', 3 => 'n3', 4 => 'n4'], $state);
    }

    public function test_two_transactions_committing_in_the_reverse_order_never_lose_a_change(): void
    {
        $this->actingAsUser();
        $cursor = $this->drain('categories', null);

        $row = fn (string $name): array => [
            'name' => 'sync-test-'.$name, 'slug' => 'sync-test-'.$name.'-'.Str::lower(Str::random(6)),
            'order' => 900, 'created_at' => now(), 'updated_at' => now(),
        ];
        $a = DB::connection('writer_a');
        $b = DB::connection('writer_b');

        $a->beginTransaction();
        $idA = $a->table('categories')->insertGetId($row('first'));
        $b->beginTransaction();
        $idB = $b->table('categories')->insertGetId($row('second'));

        // The journal numbers them in the order of the inserts; they commit in the reverse order.
        $seqs = DB::table('sync_changes')->where('table_name', 'categories')->count();
        $this->assertSame(0, $seqs, 'nothing is visible before a commit');
        $b->commit();

        // B is committed, A is not: B must wait, or a cursor moved past B would skip A.
        $during = $this->pull('categories', $cursor)->assertOk();
        $this->assertSame([], $during->json('tables.categories.upserts'));
        $cursor = $during->json('next_cursor');

        $a->commit();

        $after = $this->pull('categories', $cursor)->assertOk();
        $this->assertEqualsCanonicalizing([$idA, $idB], array_column($after->json('tables.categories.upserts'), 'id'));

        $seqOf = fn (int $id): int => (int) DB::table('sync_changes')->where('row_key', (string) $id)->where('table_name', 'categories')->value('seq');
        $this->assertLessThan($seqOf($idB), $seqOf($idA), 'A was journaled first and committed last');
    }

    public function test_hidden_columns_never_leave_and_a_user_only_gets_their_rows(): void
    {
        $user = $this->actingAsUser('user');
        $other = $this->makeUser('user');
        DB::table(self::NOTES)->insert([
            ['id' => 1, 'owner_id' => $user->id, 'title' => 'mine', 'secret' => 'hunter2'],
            ['id' => 2, 'owner_id' => $other->id, 'title' => 'theirs', 'secret' => 'hunter3'],
        ]);

        $collected = [];
        $this->drain(self::NOTES, null, $collected);

        $this->assertSame(['mine'], array_column($collected[self::NOTES], 'title'));
        $this->assertArrayNotHasKey('secret', $collected[self::NOTES][0]);
        $this->assertStringNotContainsString('hunter', (string) json_encode($collected));
    }

    public function test_a_row_that_becomes_visible_arrives_as_an_upsert(): void
    {
        $user = $this->actingAsUser('user');
        $other = $this->makeUser('user');
        DB::table(self::NOTES)->insert(['id' => 5, 'owner_id' => $other->id, 'title' => 'handed over']);
        $cursor = $this->drain(self::NOTES, null);

        DB::table(self::NOTES)->where('id', 5)->update(['owner_id' => $user->id]);

        $part = $this->pull(self::NOTES, $cursor)->assertOk()->json('tables.'.self::NOTES);
        $this->assertSame(['handed over'], array_column($part['upserts'], 'title'));
    }

    public function test_an_old_cursor_and_a_new_epoch_ask_for_a_resync(): void
    {
        $this->actingAsUser();
        $this->category('x');
        $cursor = $this->drain('categories', null);
        $this->category('y');

        // The prune removed entries newer than the cursor.
        $mark = (int) DB::table('sync_changes')->max(DB::raw('xid::text::bigint'));
        DB::table('sync_meta')->insert(['key' => 'pruned_through', 'value' => ($mark + 1).':1']);
        $this->pull('categories', $cursor)->assertOk()->assertJson(['resync' => true, 'reason' => 'cursor_expired', 'next_cursor' => null]);
        DB::table('sync_meta')->where('key', 'pruned_through')->delete();

        $epoch = $this->pull('categories', $cursor)->assertOk()->json('epoch');
        Artisan::call('sync:epoch', ['--rotate' => true]);
        $response = $this->pull('categories', $cursor)->assertOk();
        $response->assertJson(['resync' => true, 'reason' => 'epoch']);
        $this->assertNotSame($epoch, $response->json('epoch'));

        // Starting again works.
        $this->pull('categories')->assertOk()->assertJson(['resync' => false]);
    }

    public function test_a_cursor_of_another_table_list_or_garbage_is_refused(): void
    {
        $this->actingAsUser();
        $cursor = $this->drain('categories', null);

        $this->pull('categories,countries', $cursor)->assertStatus(400)->assertJsonPath('code', 'PGRST100');
        $this->pull('categories', 'not-a-cursor')->assertOk()->assertJson(['resync' => true]);
    }

    public function test_a_table_out_of_the_list_is_refused(): void
    {
        $this->actingAsUser();

        $this->pull('users')->assertStatus(404)->assertJsonPath('code', 'PGRST205');
        $this->pull('nope')->assertStatus(404);
        $this->pull('categories;drop table users')->assertStatus(400);
        $this->getJson('/sync/v1/pull')->assertStatus(400);
    }

    public function test_a_secret_table_is_refused_by_the_rule_of_the_realtime_package(): void
    {
        $this->actingAsUser();

        config(['sync.never' => [], 'realtime.unpublishable' => ['categories']]);
        $this->pull('categories')->assertStatus(403)->assertJsonPath('code', 'SYNC001');

        config(['realtime.unpublishable' => [], 'sync.never' => ['cat*']]);
        $this->pull('categories')->assertStatus(403)->assertJsonPath('code', 'SYNC001');
    }

    public function test_a_table_without_its_trigger_is_not_served(): void
    {
        $this->actingAsUser();
        app(JournalSchema::class)->remove('categories');

        try {
            $this->pull('categories')->assertStatus(503)->assertJsonPath('code', 'SYNC002');
        } finally {
            app(JournalSchema::class)->install('categories');
        }
    }

    public function test_the_caller_must_be_authenticated(): void
    {
        $this->pull('categories')->assertStatus(401);
    }

    public function test_a_caller_without_the_right_to_list_a_table_is_refused_like_the_data_api(): void
    {
        $this->actingAsUser('user');

        $rest = $this->getJson('/rest/v1/roles');
        $pull = $this->pull('roles');

        $this->assertSame($rest->status(), $pull->status());
    }

    public function test_page_size_and_table_count_are_capped(): void
    {
        $user = $this->actingAsUser('user');
        foreach (range(1, 5) as $id) {
            DB::table(self::NOTES)->insert(['id' => $id, 'owner_id' => $user->id, 'title' => "n{$id}"]);
        }

        config(['sync.max_page_size' => 2]);
        $response = $this->pull(self::NOTES, null, 100000)->assertOk();
        $this->assertCount(2, $response->json('tables.'.self::NOTES.'.upserts'));
        $this->assertTrue($response->json('has_more'));

        config(['sync.max_tables' => 1]);
        $this->pull('categories,countries')->assertStatus(400);
    }

    public function test_the_endpoint_is_rate_limited(): void
    {
        $this->actingAsUser();
        config(['sync.rate_limit' => 2]);

        $this->pull('categories')->assertOk();
        $this->pull('categories')->assertOk();
        $this->pull('categories')->assertStatus(429);
    }

    public function test_the_pull_reads_on_the_primary_and_never_on_the_replica(): void
    {
        $this->actingAsUser();
        $this->category('replica');
        config(['database.connections.replica' => config('database.connections.pgsql'), 'rest.read_connection' => 'replica', 'app.debug' => false]);

        $seen = [];
        DB::listen(function ($query) use (&$seen): void {
            $seen[$query->connectionName][] = $query->sql;
        });

        // Control: the Data API's own read does go to the replica here.
        $this->getJson('/rest/v1/categories')->assertOk();
        $this->assertNotEmpty($seen['replica'] ?? [], 'the replica is configured and used by GET /rest/v1');

        $seen = [];
        $collected = [];
        $this->drain('categories', null, $collected);
        $this->assertNotEmpty($collected['categories']);
        $this->assertArrayNotHasKey('replica', $seen, 'the pull never touches the replica');
        $this->assertNotEmpty($seen['pgsql'] ?? []);
    }
}
