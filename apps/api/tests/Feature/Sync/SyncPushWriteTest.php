<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * POST /sync/v1/push: rows created and deleted offline (step 4).
 */
class SyncPushWriteTest extends OfflineWriteTestCase
{
    private function label(string $suffix): string
    {
        return 'sync-test-'.$suffix;
    }

    public function test_a_row_is_created_with_a_reserved_id_and_answered_as_the_server_stored_it(): void
    {
        $this->actingAsUser();
        [$id] = $this->reserved(1);
        $cursor = $this->drain('categories', null);

        $result = $this->push([$this->insertOf('categories', $id, ['name' => $this->label('created'), 'icon' => 'star'])])->assertOk()->json('results.0');

        $this->assertSame('applied', $result['status']);
        $this->assertSame($id, $result['row']['id']);
        $this->assertSame($this->label('created'), $result['row']['name']);
        $this->assertNotEmpty($result['row']['slug'], 'defaults and generated values come back');
        $this->assertNotEmpty($result['row']['created_at']);
        $this->assertSame($this->label('created'), Category::query()->find($id)->name);
        $this->assertSame('insert', DB::table('sync_mutations')->where('id', $result['id'])->value('kind'));

        // Another device's pull sees the new row.
        $pulled = $this->pull('categories', $cursor)->assertOk();
        $this->assertContains($id, array_column($pulled->json('tables.categories.upserts'), 'id'));
        $this->assertSame(1, count(array_filter($this->journal('categories'), fn (object $e): bool => $e->op === 'I' && $e->row_key === (string) $id)));
    }

    public function test_the_same_insert_twice_creates_one_row(): void
    {
        $this->actingAsUser();
        [$id] = $this->reserved(1);
        $batch = [$this->insertOf('categories', $id, ['name' => $this->label('replay')])];

        $first = $this->push($batch)->assertOk()->json('results.0');
        $second = $this->push($batch)->assertOk()->json('results.0');

        $this->assertSame('applied', $first['status']);
        $this->assertSame('duplicate', $second['status']);
        $this->assertSame('applied', $second['outcome']['status']);
        $this->assertSame($id, $second['outcome']['row']['id']);
        $this->assertSame(1, Category::query()->where('name', $this->label('replay'))->count());
        $this->assertCount(1, array_filter($this->journal('categories'), fn (object $e): bool => $e->op === 'I'));
    }

    public function test_the_mutation_id_of_an_insert_cannot_be_replayed_as_a_delete_or_by_another_account(): void
    {
        $this->actingAsUser();
        [$id] = $this->reserved(1);
        $mutationId = (string) Str::uuid();
        $this->push([$this->insertOf('categories', $id, ['name' => $this->label('kind')], $mutationId)])->assertOk();

        $asDelete = $this->push([$this->deleteOf('categories', $id, [], $mutationId)])->json('results.0');
        $this->assertSame('SYNC010', $asDelete['error']['code']);
        $this->assertNotNull(Category::query()->find($id));

        $this->actingAsUser();
        $other = $this->push([$this->insertOf('categories', $id, ['name' => $this->label('kind')], $mutationId)])->json('results.0');
        $this->assertSame('SYNC010', $other['error']['code']);
    }

    public function test_an_id_that_was_not_reserved_or_is_not_the_callers_is_refused_without_a_trace(): void
    {
        $this->actingAsUser();
        $mine = $this->reserved(1)[0];
        $owner = $this->actingAsUser();
        $theirs = $this->reserved(1)[0];
        $this->actingAsUser();

        $never = max($mine, $theirs) + 5000;
        $results = $this->push([
            $this->insertOf('categories', $theirs, ['name' => $this->label('steal')]),
            $this->insertOf('categories', $never, ['name' => $this->label('never')]),
            $this->insertOf('categories', $mine, ['name' => $this->label('not-mine')]),
        ])->assertOk()->json('results');

        $this->assertSame(['rejected', 'rejected', 'rejected'], array_column($results, 'status'));
        $this->assertSame(['SYNC050', 'SYNC050', 'SYNC050'], array_map(fn (array $r): string => $r['error']['code'], $results), 'one answer for every reason');
        $this->assertSame(0, Category::query()->where('name', 'like', 'sync-test-%')->count());
        $this->assertNotNull($owner);
    }

    public function test_a_reserved_id_is_used_once_and_a_validation_failure_does_not_spend_it(): void
    {
        $this->actingAsUser();
        [$id] = $this->reserved(1);

        $bad = $this->push([$this->insertOf('categories', $id, ['name' => str_repeat('x', 60)])])->assertOk()->json('results.0');
        $this->assertSame('rejected', $bad['status']);
        $this->assertSame('PT422', $bad['error']['code']);
        $this->assertSame('{}', DB::table('sync_id_blocks')->value('used_ids'), 'the spend was undone with the refused insert');

        $good = $this->push([$this->insertOf('categories', $id, ['name' => $this->label('retry')])])->json('results.0');
        $this->assertSame('applied', $good['status']);

        $again = $this->push([$this->insertOf('categories', $id, ['name' => $this->label('twice')])])->json('results.0');
        $this->assertSame('SYNC050', $again['error']['code']);
        $this->assertSame(1, Category::query()->where('name', 'like', 'sync-test-%')->count());
    }

    public function test_an_expired_block_is_refused(): void
    {
        $this->actingAsUser();
        [$id] = $this->reserved(1);
        DB::table('sync_id_blocks')->update(['expires_at' => now()->subMinute()]);

        $result = $this->push([$this->insertOf('categories', $id, ['name' => $this->label('expired')])])->json('results.0');

        $this->assertSame('SYNC050', $result['error']['code']);
        $this->assertSame(0, Category::query()->where('name', $this->label('expired'))->count());
    }

    public function test_an_online_insert_and_a_reserved_insert_never_collide(): void
    {
        $this->actingAsUser();
        $ids = $this->reserved(3);
        $online = $this->postJson('/rest/v1/categories', ['name' => $this->label('online')], ['Prefer' => 'return=representation'])->assertStatus(201)->json('0.id');

        $results = $this->push(array_map(fn (int $id): array => $this->insertOf('categories', $id, ['name' => $this->label('off-'.$id)]), $ids))->json('results');

        $this->assertSame(['applied', 'applied', 'applied'], array_column($results, 'status'));
        $this->assertNotContains($online, $ids);
    }

    public function test_columns_that_may_not_be_set_are_refused_and_not_ledgered(): void
    {
        $this->actingAsUser();
        [$id] = $this->reserved(1);

        $results = $this->push([
            $this->insertOf('categories', $id, ['name' => $this->label('c1'), 'id' => 1]),
            $this->insertOf('categories', $id, ['name' => $this->label('c2'), 'slug' => 'x']),
            $this->insertOf('categories', $id, ['name' => $this->label('c3'), 'nope' => 'x']),
            $this->insertOf('categories', $id, ['name' => $this->label('c4'), 'created_at' => '2000-01-01']),
            $this->insertOf('categories', $id, ['name' => $this->label('c5'), 'position_type' => 'before']),
        ])->assertOk()->json('results');

        $this->assertSame(array_fill(0, 5, 'rejected'), array_column($results, 'status'));
        $this->assertSame(array_fill(0, 5, '42501'), array_map(fn (array $r): string => $r['error']['code'], $results));
        $this->assertSame(0, DB::table('sync_mutations')->count());
        $this->assertSame(0, Category::query()->where('name', 'like', 'sync-test-%')->count());
    }

    public function test_bad_keys_and_kinds_the_table_does_not_take_are_refused_from_the_mutation_alone(): void
    {
        $this->actingAsUser();
        $uuid = (string) Str::uuid();

        $results = $this->push([
            $this->insertOf('categories', 'abc', ['name' => 'x']),
            $this->insertOf('categories', 0, ['name' => 'x']),
            $this->insertOf('categories', $uuid, ['name' => 'x']),
            $this->insertOf(self::ITEMS, '7', ['name' => 'x', 'owner_id' => 1]),
            $this->insertOf(self::ITEMS, '00000000-0000-1000-8000-000000000000', ['name' => 'x', 'owner_id' => 1]),
            $this->insertOf(self::ITEMS, 'not-a-uuid', ['name' => 'x', 'owner_id' => 1]),
            $this->insertOf(self::NOTES, 1, ['title' => 'x']),
            $this->insertOf('countries', 1, ['name' => 'x']),
        ])->assertOk()->json('results');

        $this->assertSame(['SYNC051', 'SYNC051', 'SYNC051', 'SYNC051', 'SYNC051', 'SYNC051', 'SYNC021', 'SYNC020'], array_map(fn (array $r): string => $r['error']['code'], $results));
        $this->assertSame(0, DB::table('sync_mutations')->count());
    }

    public function test_the_uuid_key_is_the_devices_and_a_collision_is_rejected_never_an_overwrite(): void
    {
        $owner = $this->actingAsUser('user');
        $uuid = (string) Str::uuid();

        $first = $this->push([$this->insertOf(self::ITEMS, $uuid, ['name' => 'mine', 'owner_id' => $owner->id])])->assertOk()->json('results.0');
        $this->assertSame('applied', $first['status']);
        $this->assertSame($uuid, $first['row']['id']);
        $this->assertSame($uuid, DB::table(self::ITEMS)->value('id'));

        // Upper case is the same key; a different mutation on the same key is a collision.
        $second = $this->push([$this->insertOf(self::ITEMS, strtoupper($uuid), ['name' => 'other', 'owner_id' => $owner->id])])->assertOk()->json('results.0');
        $this->assertSame('rejected', $second['status']);
        $this->assertSame(1, DB::table(self::ITEMS)->count());
        $this->assertSame('mine', DB::table(self::ITEMS)->value('name'));

        // A v7 uuid is accepted too, and a replay does not create another row.
        $v7 = '018f6b0e-7c1a-7a2b-8c3d-4e5f60718293';
        $batch = [$this->insertOf(self::ITEMS, $v7, ['name' => 'seven', 'owner_id' => $owner->id])];
        $this->assertSame('applied', $this->push($batch)->json('results.0.status'));
        $this->assertSame('duplicate', $this->push($batch)->json('results.0.status'));
        $this->assertSame(2, DB::table(self::ITEMS)->count());
    }

    public function test_row_level_security_still_decides_what_may_be_created_and_deleted(): void
    {
        $owner = $this->makeUser('user');
        $stranger = $this->actingAsUser('user');
        $uuid = (string) Str::uuid();

        $forged = $this->push([$this->insertOf(self::ITEMS, $uuid, ['name' => 'forged', 'owner_id' => $owner->id])])->assertOk()->json('results.0');
        $this->assertSame('rejected', $forged['status']);
        $this->assertSame(0, DB::table(self::ITEMS)->count());

        DB::table(self::NOTES)->insert(['id' => 1, 'owner_id' => $owner->id, 'title' => 'private']);
        $foreign = $this->push([$this->deleteOf(self::NOTES, 1)])->json('results.0');
        $absent = $this->push([$this->deleteOf(self::NOTES, 999)])->json('results.0');
        unset($foreign['id'], $absent['id']);
        $this->assertSame('gone', $foreign['status']);
        $this->assertSame($foreign, $absent, 'a row the caller cannot see answers like one that does not exist');
        $this->assertSame(1, DB::table(self::NOTES)->count());
        $this->assertNotNull($stranger);
    }

    public function test_insert_update_and_delete_queued_offline_apply_in_the_order_sent(): void
    {
        $this->actingAsUser();
        [$id] = $this->reserved(1);
        $cursor = $this->drain('categories', null);

        $results = $this->push([
            $this->insertOf('categories', $id, ['name' => $this->label('chain')]),
            $this->updateOf('categories', $id, ['name' => $this->label('chain-2')], ['name' => $this->label('chain')]),
            $this->deleteOf('categories', $id, ['name' => $this->label('chain-2')]),
        ])->assertOk()->json('results');

        $this->assertSame(['applied', 'applied', 'applied'], array_column($results, 'status'));
        $this->assertSame($this->label('chain-2'), $results[1]['row']['name']);
        $this->assertNull(Category::query()->find($id));
        $ops = array_map(fn (object $e): string => $e->op, array_filter($this->journal('categories'), fn (object $e): bool => $e->row_key === (string) $id));
        $this->assertSame(['I', 'U', 'D'], array_values($ops));

        // The tombstone reaches another device.
        $pulled = $this->pull('categories', $cursor)->assertOk();
        $this->assertContains((string) $id, array_map('strval', $pulled->json('tables.categories.deleted')));
    }

    public function test_what_follows_an_insert_that_did_not_apply_depends_on_it(): void
    {
        $this->actingAsUser();
        [$id, $other] = $this->reserved(2);
        $insertId = (string) Str::uuid();

        $results = $this->push([
            $this->insertOf('categories', $id, ['name' => str_repeat('x', 60)], $insertId),
            $this->updateOf('categories', $id, ['name' => 'sync-test-dep'], ['name' => 'x']),
            $this->deleteOf('categories', $id),
            $this->insertOf('categories', $other, ['name' => $this->label('independent')]),
        ])->assertOk()->json('results');

        $this->assertSame(['rejected', 'rejected', 'rejected', 'applied'], array_column($results, 'status'));
        $this->assertSame('SYNC070', $results[1]['error']['code']);
        $this->assertSame('SYNC070', $results[2]['error']['code']);
        $this->assertSame($insertId, $results[1]['error']['details']);
        $this->assertNotSame('gone', $results[1]['status']);
        $this->assertSame(2, DB::table('sync_mutations')->count(), 'the refused insert and the independent one are ledgered, the dependency answers are not');
    }

    public function test_a_delete_removes_the_row_and_a_replay_answers_what_was_answered(): void
    {
        $this->actingAsUser();
        $category = $this->category('del');
        $cursor = $this->drain('categories', null);
        $batch = [$this->deleteOf('categories', $category->id, ['name' => $category->name])];

        $first = $this->push($batch)->assertOk()->json('results.0');
        $second = $this->push($batch)->assertOk()->json('results.0');

        $this->assertSame('applied', $first['status']);
        $this->assertSame('duplicate', $second['status']);
        $this->assertSame('applied', $second['outcome']['status']);
        $this->assertArrayNotHasKey('row', $second['outcome']);
        $this->assertNull(Category::query()->find($category->id));
        $this->assertCount(1, array_filter($this->journal('categories'), fn (object $e): bool => $e->op === 'D'));

        $pulled = $this->pull('categories', $cursor)->assertOk();
        $this->assertContains((string) $category->id, array_map('strval', $pulled->json('tables.categories.deleted')));
    }

    public function test_deleting_a_row_that_is_not_there_is_gone_with_one_answer(): void
    {
        $this->actingAsUser();
        $category = $this->category('twice');
        $this->push([$this->deleteOf('categories', $category->id)])->assertOk();

        $again = $this->push([$this->deleteOf('categories', $category->id)])->json('results.0');
        $never = $this->push([$this->deleteOf('categories', 987654)])->json('results.0');
        $nonsense = $this->push([$this->deleteOf('categories', 'abc')])->json('results.0');
        unset($again['id'], $never['id'], $nonsense['id']);

        $this->assertSame('gone', $again['status']);
        $this->assertSame($again, $never);
        $this->assertSame($again, $nonsense);
    }

    public function test_a_row_changed_since_the_base_is_not_deleted_silently(): void
    {
        $this->actingAsUser();
        $category = $this->category('stale');
        $category->update(['name' => $this->label('stale-theirs')]);

        $result = $this->push([$this->deleteOf('categories', $category->id, ['name' => $this->label('stale')])])->assertOk()->json('results.0');

        $this->assertSame('conflict', $result['status']);
        $this->assertSame(['name'], $result['columns']);
        $this->assertSame($this->label('stale-theirs'), $result['server']['name']);
        $this->assertNotNull(Category::query()->find($category->id), 'nothing was deleted');

        // The user confirms: the same delete without a base goes through.
        $forced = $this->push([$this->deleteOf('categories', $category->id)])->json('results.0');
        $this->assertSame('applied', $forced['status']);
        $this->assertNull(Category::query()->find($category->id));
    }

    public function test_a_base_naming_an_unknown_column_is_refused_and_a_row_that_may_not_be_deleted_is_rejected_before_the_comparison(): void
    {
        $owner = $this->actingAsUser('user');
        $category = $this->category('cols');
        DB::table(self::ITEMS)->insert(['id' => $frozen = (string) Str::uuid(), 'owner_id' => $owner->id, 'name' => 'frozen', 'created_at' => now(), 'updated_at' => now()]);

        $admin = $this->actingAsUser();
        // A key that is not a column protects nothing: ignored, not an error.
        $unknown = $this->push([$this->deleteOf('categories', $category->id, ['nope' => 1, 'display_name' => 'x'])])->json('results.0');
        $this->assertSame('applied', $unknown['status']);
        $this->assertNotNull($admin);

        // Seen, not deletable: rejected even though the base is stale (nothing is revealed by a conflict).
        Sanctum::actingAs($owner, ['*'], 'sanctum');
        $refused = $this->push([$this->deleteOf(self::ITEMS, $frozen, ['name' => 'something else'])])->json('results.0');
        $this->assertSame('rejected', $refused['status']);
        $this->assertSame('42501', $refused['error']['code']);
        $this->assertSame(1, DB::table(self::ITEMS)->whereNull('deleted_at')->count());
    }

    public function test_the_row_exactly_as_a_pull_shows_it_is_a_valid_base_for_a_delete(): void
    {
        $this->actingAsUser();
        $one = $this->category('pb1');
        $two = $this->category('pb2');
        $three = $this->category('pb3');
        $pulled = collect($this->drain_rows())->keyBy('id');

        // The Resource's computed keys (display_name...) and timestamps are part of the object.
        $this->assertArrayHasKey('display_name', $pulled[$one->id]);
        $this->assertSame('applied', $this->push([$this->deleteOf('categories', $one->id, $pulled[$one->id])])->json('results.0.status'));

        // Somebody else edits a real column: still a conflict.
        $two->update(['name' => 'sync-test-pb2-theirs']);
        $conflict = $this->push([$this->deleteOf('categories', $two->id, $pulled[$two->id])])->json('results.0');
        $this->assertSame('conflict', $conflict['status']);
        $this->assertContains('name', $conflict['columns']);
        $this->assertNotNull(Category::query()->find($two->id));

        // Another language between the pull and the push: nothing meaningful changed.
        $result = $this->withHeader('Accept-Language', 'pt')->push([$this->deleteOf('categories', $three->id, $pulled[$three->id])])->json('results.0');
        $this->assertSame('applied', $result['status']);

        // Only a touch of the timestamp: not a conflict.
        $four = $this->category('pb4');
        $row = collect($this->drain_rows())->keyBy('id')[$four->id];
        DB::table('categories')->where('id', $four->id)->update(['updated_at' => now()->addMinute()]);
        $this->assertSame('applied', $this->push([$this->deleteOf('categories', $four->id, $row)])->json('results.0.status'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function drain_rows(): array
    {
        $collected = [];
        $this->drain('categories', null, $collected);

        return $collected['categories'] ?? [];
    }

    public function test_a_soft_deleting_table_keeps_the_row_marked_and_deleting_again_is_applied(): void
    {
        $owner = $this->actingAsUser('user');
        $uuid = (string) Str::uuid();
        $this->push([$this->insertOf(self::ITEMS, $uuid, ['name' => 'soft', 'owner_id' => $owner->id])])->assertOk();
        $cursor = $this->drain(self::ITEMS, null);

        $first = $this->push([$this->deleteOf(self::ITEMS, $uuid, ['name' => 'soft'])])->assertOk()->json('results.0');
        $this->assertSame('applied', $first['status']);
        $this->assertNotNull(DB::table(self::ITEMS)->where('id', $uuid)->value('deleted_at'), 'soft deleted, as the Data API does');

        $second = $this->push([$this->deleteOf(self::ITEMS, $uuid)])->json('results.0');
        $this->assertSame('applied', $second['status']);
        $this->assertTrue($second['noop']);

        // The Data API's reader no longer lists it: the other device is told to sweep, and drops the row.
        $pulled = $this->pull(self::ITEMS, $cursor)->assertOk();
        $this->assertSame([], $pulled->json('tables.'.self::ITEMS.'.upserts'));
        $this->assertTrue($pulled->json('tables.'.self::ITEMS.'.sweep'));

        // Somebody else's trashed row is no more visible than a live one.
        $this->actingAsUser('user');
        $theirs = $this->push([$this->deleteOf(self::ITEMS, $uuid)])->json('results.0');
        $this->assertSame('gone', $theirs['status']);
    }

    public function test_a_conflict_is_ledgered_without_row_data_and_a_replay_shows_what_the_caller_may_see_now(): void
    {
        $owner = $this->actingAsUser('user');
        DB::table(self::ITEMS)->insert(['id' => $uuid = (string) Str::uuid(), 'owner_id' => $owner->id, 'name' => 'now', 'created_at' => now(), 'updated_at' => now()]);
        $batch = [$this->deleteOf(self::ITEMS, $uuid, ['name' => 'before'])];

        $first = $this->push($batch)->assertOk()->json('results.0');
        $this->assertSame('conflict', $first['status']);
        $this->assertSame('now', $first['server']['name']);
        $stored = (string) DB::table('sync_mutations')->where('id', $first['id'])->value('outcome');
        $this->assertStringNotContainsString('server', $stored);
        $this->assertStringNotContainsString('now', $stored);

        $again = $this->push($batch)->json('results.0');
        $this->assertSame('duplicate', $again['status']);
        $this->assertSame('conflict', $again['outcome']['status']);
        $this->assertSame(['name'], $again['outcome']['columns']);
        $this->assertSame('now', $again['outcome']['server']['name']);

        // The caller loses the right to see the row: the replay shows nothing of it.
        DB::table(self::ITEMS)->where('id', $uuid)->update(['owner_id' => $owner->id + 1000, 'name' => 'secret']);
        $hidden = $this->push($batch)->json('results.0');
        $this->assertSame('conflict', $hidden['outcome']['status']);
        $this->assertNull($hidden['outcome']['server']);
        $this->assertStringNotContainsString('secret', (string) json_encode($hidden));
    }

    public function test_an_update_conflict_replays_with_the_current_values_of_the_changed_columns_only(): void
    {
        $this->actingAsUser();
        $category = $this->category('lc');
        $category->update(['name' => 'sync-test-lc-theirs']);
        $mutation = $this->updateOf('categories', $category->id, ['name' => 'sync-test-lc-mine'], ['name' => 'sync-test-lc']);

        $this->push([$mutation])->assertOk();
        $category->update(['name' => 'sync-test-lc-theirs-2']);
        $again = $this->push([$mutation])->json('results.0');

        $this->assertSame(['name' => 'sync-test-lc-theirs-2'], $again['outcome']['server']);
    }

    public function test_a_key_that_does_not_match_after_the_insert_refuses_that_mutation_only_and_burns_the_id(): void
    {
        $this->actingAsUser();
        [$warm, $id, $next] = $this->reserved(3);
        $this->push([$this->insertOf('categories', $warm, ['name' => $this->label('warm')])])->assertOk();

        // Another listener, registered after the one of the key, takes the key away.
        Category::creating(function (Category $category): void {
            if ($category->name === 'sync-test-moved') {
                $category->id = 4000000;
            }
        });
        $results = $this->push([
            $this->insertOf('categories', $id, ['name' => 'sync-test-moved']),
            $this->insertOf('categories', $next, ['name' => $this->label('after')]),
        ])->assertOk()->json('results');

        $this->assertSame(['rejected', 'applied'], array_column($results, 'status'));
        $this->assertSame('SYNC053', $results[0]['error']['code']);
        $this->assertSame(0, Category::query()->where('name', 'sync-test-moved')->count());
        $this->assertNull(Category::query()->find(4000000));
        $this->assertContains($id, array_map('intval', explode(',', trim((string) DB::table('sync_id_blocks')->value('used_ids'), '{}'))), 'the id is spent for good');
        $again = $this->push([$this->insertOf('categories', $id, ['name' => $this->label('reuse')])])->json('results.0');
        $this->assertSame('SYNC050', $again['error']['code']);
        $this->assertSame(0, DB::table('sync_mutations')->where('id', $results[0]['id'])->count(), 'the refused mutation is not ledgered');
    }

    public function test_a_blocked_account_and_a_foreign_batch_apply_nothing_for_the_new_kinds(): void
    {
        $user = $this->actingAsUser();
        [$id] = $this->reserved(1);
        $other = $this->makeUser();
        $batch = [$this->insertOf('categories', $id, ['name' => $this->label('nope')])];

        $this->postJson('/sync/v1/push', ['user' => (string) $other->id, 'mutations' => $batch])->assertStatus(409)->assertJsonPath('code', 'SYNC040');
        $user->forceFill(['is_blocked' => true])->save();
        $this->push($batch)->assertStatus(403);

        $this->assertSame(0, Category::query()->where('name', $this->label('nope'))->count());
        $this->assertSame(0, DB::table('sync_mutations')->count());
        $this->assertSame('{}', DB::table('sync_id_blocks')->value('used_ids'));
    }

    public function test_the_shape_of_the_new_kinds_is_checked_before_anything_is_applied_and_refuses_that_mutation_alone(): void
    {
        $this->actingAsUser();
        $uuid = (string) Str::uuid();
        $good = $this->updateOf('categories', 1, ['name' => 'a'], ['name' => 'b']);

        foreach ([
            ['id' => $uuid, 'kind' => 'upsert', 'table' => 'categories', 'key' => 1, 'values' => ['name' => 'a']],
            ['id' => $uuid, 'kind' => 'insert', 'table' => 'categories', 'key' => 1],
            ['id' => $uuid, 'kind' => 'insert', 'table' => 'categories', 'key' => 1, 'values' => []],
            ['id' => $uuid, 'kind' => 'insert', 'table' => 'categories', 'key' => 1, 'values' => ['name' => 'a'], 'base' => ['name' => 'a']],
            ['id' => $uuid, 'kind' => 'insert', 'table' => 'categories', 'key' => 1, 'values' => ['name' => ['a']]],
            ['id' => $uuid, 'kind' => 'delete', 'table' => 'categories', 'key' => 1, 'values' => ['name' => 'a']],
            ['id' => $uuid, 'kind' => 'delete', 'table' => 'categories', 'key' => 1, 'changes' => ['name' => 'a']],
            ['id' => $uuid, 'kind' => 'update', 'table' => 'categories', 'key' => 1, 'values' => ['name' => 'a']],
        ] as $bad) {
            $results = $this->push([$good, $bad])->assertOk()->json('results');
            $this->assertSame('rejected', $results[1]['status']);
            $this->assertSame(0, DB::table('sync_mutations')->where('id', $uuid)->count(), 'a refusal decided from the mutation alone is not ledgered');
        }

        config(['sync.push.max_changes' => 1]);
        $insert = $this->insertOf('categories', 1, ['name' => 'a', 'icon' => 'b']);
        $this->push([$insert])->assertOk()->assertJsonPath('results.0.error.code', 'SYNC033');
        $this->assertSame(0, DB::table('sync_mutations')->where('id', $insert['id'])->count());
    }
}
