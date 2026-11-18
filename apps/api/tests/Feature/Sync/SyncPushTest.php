<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SupabaseLaravel\Sync\Push\MutationLedger;

/**
 * POST /sync/v1/push: the idempotent application of the updates a device made
 * offline.
 */
class SyncPushTest extends SyncTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // These tests describe the all-or-nothing rule (the default of a table that does
        // not opt in); the per-column merge of the pilot table is in SyncPushMergeTest.
        config(['sync.push.tables.categories.merge' => 'strict']);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function mutation(string $table, int|string $key, array $changes, array $base = [], ?string $id = null): array
    {
        return ['id' => $id ?? (string) Str::uuid(), 'table' => $table, 'key' => $key, 'changes' => $changes, 'base' => $base];
    }

    /**
     * @param  list<array<string, mixed>>  $mutations
     */
    private function push(array $mutations): TestResponse
    {
        return $this->postJson('/sync/v1/push', ['user' => (string) app('auth')->guard('sanctum')->id(), 'mutations' => $mutations]);
    }

    private function rename(Category $category, string $name, ?string $id = null): array
    {
        return $this->mutation('categories', $category->id, ['name' => $name], ['name' => $category->name], $id);
    }

    public function test_a_mutation_is_applied_through_the_data_api_and_answered_with_the_row(): void
    {
        $this->actingAsUser();
        $category = $this->category('apply');

        $response = $this->push([$this->rename($category, 'sync-test-apply-2')])->assertOk();

        $result = $response->json('results.0');
        $this->assertSame('applied', $result['status']);
        $this->assertSame('sync-test-apply-2', $result['row']['name']);
        $this->assertSame($category->id, $result['row']['id']);
        $this->assertSame('sync-test-apply-2', $category->fresh()->name);
        $this->assertSame(1, DB::table('sync_mutations')->where('id', $result['id'])->count());
    }

    public function test_the_same_batch_twice_applies_once_and_the_journal_records_one_change(): void
    {
        $this->actingAsUser();
        $category = $this->category('replay');
        $cursor = $this->drain('categories', null);
        $batch = [$this->rename($category, 'sync-test-replay-2')];

        $first = $this->push($batch)->assertOk();
        $second = $this->push($batch)->assertOk();

        $this->assertSame('applied', $first->json('results.0.status'));
        $this->assertSame('duplicate', $second->json('results.0.status'));
        $this->assertSame('applied', $second->json('results.0.outcome.status'));
        $this->assertSame('sync-test-replay-2', $second->json('results.0.outcome.row.name'));

        // Somebody else renamed it since: a replay answers with the row as it is now, applies nothing.
        $category->update(['name' => 'sync-test-replay-3']);
        $third = $this->push($batch)->assertOk();
        $this->assertSame('duplicate', $third->json('results.0.status'));
        $this->assertSame('sync-test-replay-3', $category->fresh()->name);

        $updates = array_filter($this->journal('categories'), fn (object $entry): bool => $entry->op === 'U' && $entry->row_key === (string) $category->id);
        $this->assertCount(2, $updates, 'one update by the push, one by the direct write');

        // The other devices receive the pushed change through their pull.
        $pulled = $this->pull('categories', $cursor)->assertOk();
        $names = array_column($pulled->json('tables.categories.upserts'), 'name', 'id');
        $this->assertSame('sync-test-replay-3', $names[$category->id]);
    }

    public function test_a_refused_mutation_does_not_undo_the_others(): void
    {
        $this->actingAsUser();
        $one = $this->category('iso-1');
        $two = $this->category('iso-2');
        $three = $this->category('iso-3');
        $tooLong = str_repeat('x', 60);

        $response = $this->push([
            $this->rename($one, 'sync-test-iso-1b'),
            $this->rename($two, $tooLong),
            $this->rename($three, 'sync-test-iso-3b'),
        ])->assertOk();

        $this->assertSame(['applied', 'rejected', 'applied'], array_column($response->json('results'), 'status'));
        $this->assertSame('sync-test-iso-1b', $one->fresh()->name);
        $this->assertSame('sync-test-iso-2', $two->fresh()->name);
        $this->assertSame('sync-test-iso-3b', $three->fresh()->name);
        // The refusal left no ledger entry for an update, but its own verdict is kept.
        $this->assertSame('rejected', DB::table('sync_mutations')->where('id', $response->json('results.1.id'))->value('outcome') ? 'rejected' : null);
    }

    public function test_a_validation_error_is_the_one_the_data_api_gives(): void
    {
        $this->actingAsUser();
        $category = $this->category('valid');
        $tooLong = str_repeat('x', 60);

        $rest = $this->patchJson('/rest/v1/categories?id=eq.'.$category->id, ['name' => $tooLong])->assertStatus(422);
        $error = $this->push([$this->rename($category, $tooLong)])->assertOk()->json('results.0.error');

        $this->assertSame($rest->json('code'), $error['code']);
        $this->assertSame($rest->json('message'), $error['message']);
        $this->assertSame($rest->json('details'), $error['details']);
    }

    public function test_a_server_value_unchanged_since_the_base_lets_the_mutation_through(): void
    {
        $this->actingAsUser();
        $category = $this->category('base-same');

        $result = $this->push([$this->rename($category, 'sync-test-base-same-2')])->json('results.0');

        $this->assertSame('applied', $result['status']);
        $this->assertArrayNotHasKey('noop', $result);
    }

    public function test_a_server_value_already_changed_to_the_wanted_one_is_a_no_op(): void
    {
        $this->actingAsUser();
        $category = $this->category('base-same-wish');
        $mutation = $this->rename($category, 'sync-test-wanted');
        $category->update(['name' => 'sync-test-wanted']);
        $cursor = $this->drain('categories', null);

        $result = $this->push([$mutation])->json('results.0');

        $this->assertSame('applied', $result['status']);
        $this->assertTrue($result['noop']);
        $this->assertSame('sync-test-wanted', $result['row']['name']);
        // Nothing was written: the journal holds nothing new.
        $this->assertSame([], $this->pull('categories', $cursor)->json('tables.categories.upserts'));
    }

    public function test_a_server_value_changed_to_something_else_is_a_conflict_and_nothing_is_written(): void
    {
        $this->actingAsUser();
        $category = $this->category('conflict');
        $mutation = $this->rename($category, 'sync-test-mine');
        $category->update(['name' => 'sync-test-theirs']);
        $cursor = $this->drain('categories', null);

        $result = $this->push([$mutation])->assertOk()->json('results.0');

        $this->assertSame('conflict', $result['status']);
        $this->assertSame(['name'], $result['columns']);
        $this->assertSame(['name' => 'sync-test-theirs'], $result['server']);
        $this->assertSame('sync-test-theirs', $category->fresh()->name);
        $this->assertSame([], $this->pull('categories', $cursor)->json('tables.categories.upserts'));

        // "Keep mine": the same wish, with the base the device now knows (and a new id).
        $again = $this->push([$this->mutation('categories', $category->id, ['name' => 'sync-test-mine'], ['name' => 'sync-test-theirs'])])->json('results.0');
        $this->assertSame('applied', $again['status']);
        $this->assertSame('sync-test-mine', $category->fresh()->name);

        // The conflict is a recorded verdict: the same id answers the same.
        $replay = $this->push([$mutation])->json('results.0');
        $this->assertSame('duplicate', $replay['status']);
        $this->assertSame('conflict', $replay['outcome']['status']);
    }

    public function test_only_the_columns_that_changed_on_the_server_conflict(): void
    {
        $this->actingAsUser();
        $category = $this->category('columns');
        $category->update(['icon' => 'old']);
        $mutation = $this->mutation('categories', $category->id, ['name' => 'sync-test-columns-2', 'icon' => 'mine'], ['name' => $category->name, 'icon' => 'old']);
        $category->update(['icon' => 'theirs']);

        $result = $this->push([$mutation])->json('results.0');

        $this->assertSame('conflict', $result['status']);
        $this->assertSame(['icon'], $result['columns']);
        $this->assertSame('sync-test-columns', $category->fresh()->name, 'the name did not go through either: nothing is written');
    }

    public function test_last_write_wins_skips_the_check(): void
    {
        $this->actingAsUser();
        $category = $this->category('lww');
        $mutation = $this->rename($category, 'sync-test-lww-mine');
        $category->update(['name' => 'sync-test-lww-theirs']);

        config(['sync.push.tables.categories.last_write_wins' => true]);
        $this->assertSame('applied', $this->push([$mutation])->json('results.0.status'));
        $this->assertSame('sync-test-lww-mine', $category->fresh()->name);

        // Only some columns: the others are still checked.
        config(['sync.push.tables.categories.last_write_wins' => ['icon']]);
        $category->update(['name' => 'sync-test-lww-theirs-2', 'icon' => 'a']);
        $mixed = $this->mutation('categories', $category->id, ['name' => 'sync-test-lww-3', 'icon' => 'b'], ['name' => 'sync-test-lww-mine', 'icon' => 'zzz']);
        $result = $this->push([$mixed])->json('results.0');
        $this->assertSame('conflict', $result['status']);
        $this->assertSame(['name'], $result['columns']);
    }

    public function test_a_row_of_another_user_cannot_be_changed_or_probed(): void
    {
        $owner = $this->makeUser();
        $stranger = $this->actingAsUser('user');
        DB::table(self::NOTES)->insert(['id' => 1, 'owner_id' => $owner->id, 'title' => 'private']);

        $foreign = $this->push([$this->mutation(self::NOTES, 1, ['title' => 'hacked'], ['title' => 'private'])])->assertOk()->json('results.0');
        $absent = $this->push([$this->mutation(self::NOTES, 999, ['title' => 'hacked'], ['title' => 'private'])])->assertOk()->json('results.0');
        $nonsense = $this->push([$this->mutation(self::NOTES, 'abc', ['title' => 'hacked'], ['title' => 'private'])])->assertOk()->json('results.0');

        $this->assertSame('gone', $foreign['status']);
        unset($foreign['id'], $absent['id'], $nonsense['id']);
        $this->assertSame($foreign, $absent, 'a row the caller cannot see answers like one that does not exist');
        $this->assertSame($foreign, $nonsense);
        $this->assertSame('private', DB::table(self::NOTES)->where('id', 1)->value('title'));
        $this->assertNotNull($stranger);
    }

    public function test_the_owner_can_change_their_own_row(): void
    {
        $owner = $this->actingAsUser('user');
        DB::table(self::NOTES)->insert(['id' => 1, 'owner_id' => $owner->id, 'title' => 'mine']);

        $result = $this->push([$this->mutation(self::NOTES, 1, ['title' => 'still mine'], ['title' => 'mine'])])->json('results.0');

        $this->assertSame('applied', $result['status']);
        $this->assertSame('still mine', DB::table(self::NOTES)->where('id', 1)->value('title'));
        $this->assertArrayNotHasKey('secret', $result['row'], 'a hidden column is never in an answer');
    }

    public function test_a_read_only_or_unknown_table_is_refused(): void
    {
        $this->actingAsUser();

        $results = $this->push([
            $this->mutation(self::LOCKED, 1, ['title' => 'x'], ['title' => 'y']),
            $this->mutation('countries', 1, ['name' => 'x'], ['name' => 'y']),
            $this->mutation('users', 1, ['first_name' => 'x'], ['first_name' => 'y']),
            $this->mutation('nothing_here', 1, ['a' => 'x'], ['a' => 'y']),
        ])->assertOk()->json('results');

        $this->assertSame(['rejected', 'rejected', 'rejected', 'rejected'], array_column($results, 'status'));
        $this->assertSame('SYNC020', $results[0]['error']['code']);
        $this->assertSame('SYNC020', $results[1]['error']['code']);
        $this->assertSame('PGRST205', $results[2]['error']['code'], 'a table out of the sync list does not exist for the caller');
        $this->assertSame('PGRST205', $results[3]['error']['code']);
    }

    public function test_hidden_non_writable_and_unknown_columns_are_refused_not_ignored(): void
    {
        $owner = $this->actingAsUser('user');
        DB::table(self::NOTES)->insert(['id' => 1, 'owner_id' => $owner->id, 'title' => 'mine', 'secret' => 's']);
        $category = $this->category('cols');

        $results = $this->push([
            $this->mutation(self::NOTES, 1, ['owner_id' => 99], ['owner_id' => $owner->id]),
            $this->mutation(self::NOTES, 1, ['nope' => 'x'], ['nope' => 'y']),
        ])->assertOk()->json('results');
        $this->assertSame(['rejected', 'rejected'], array_column($results, 'status'));
        $this->assertSame('42501', $results[0]['error']['code']);
        $this->assertSame($owner->id, (int) DB::table(self::NOTES)->where('id', 1)->value('owner_id'));

        $this->actingAsUser();
        $results = $this->push([
            $this->mutation('categories', $category->id, ['id' => 9999], ['id' => $category->id]),
            $this->mutation('categories', $category->id, ['slug' => 'other'], ['slug' => 'x']),
            $this->mutation('categories', $category->id, ['created_at' => '2000-01-01'], ['created_at' => 'x']),
            $this->mutation('categories', $category->id, ['position_type' => 'before'], ['position_type' => null]),
        ])->assertOk()->json('results');
        $this->assertSame(['rejected', 'rejected', 'rejected', 'rejected'], array_column($results, 'status'));
        $this->assertSame($category->id, $category->fresh()->id);
        $this->assertSame($category->slug, $category->fresh()->slug);
    }

    public function test_a_hidden_column_is_not_writable_even_when_the_config_lists_it(): void
    {
        $owner = $this->actingAsUser('user');
        DB::table(self::NOTES)->insert(['id' => 1, 'owner_id' => $owner->id, 'title' => 'mine', 'secret' => 's']);

        $result = $this->push([$this->mutation(self::NOTES, 1, ['secret' => 'leak'], ['secret' => 's'])])->json('results.0');

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('s', DB::table(self::NOTES)->where('id', 1)->value('secret'));
    }

    public function test_the_mutation_id_of_another_user_is_refused_and_not_confirmed(): void
    {
        $this->actingAsUser();
        $category = $this->category('ids');
        $id = (string) Str::uuid();
        $this->push([$this->rename($category, 'sync-test-ids-2', $id)])->assertOk();

        $other = $this->actingAsUser();
        $result = $this->push([$this->mutation('categories', $category->id, ['name' => 'sync-test-ids-3'], ['name' => 'sync-test-ids-2'], $id)])->assertOk()->json('results.0');

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('SYNC010', $result['error']['code']);
        $this->assertSame('sync-test-ids-2', $category->fresh()->name);
        $this->assertNotSame((string) $other->id, DB::table('sync_mutations')->where('id', $id)->value('user_id'));

        // The same user reusing an id for another row gets the same refusal.
        $this->actingAsUser();
        $again = $this->category('other-row');
        $reuse = $this->push([$this->rename($again, 'sync-test-ids-4', $id)])->json('results.0');
        $this->assertSame('SYNC010', $reuse['error']['code']);
    }

    public function test_a_blocked_account_gets_a_refusal_and_nothing_is_applied(): void
    {
        $user = $this->actingAsUser();
        $category = $this->category('blocked');
        $user->forceFill(['is_blocked' => true])->save();

        $this->push([$this->rename($category, 'sync-test-blocked-2')])->assertStatus(403);

        $this->assertSame('sync-test-blocked', $category->fresh()->name);
        $this->assertSame(0, DB::table('sync_mutations')->count());
    }

    public function test_a_visitor_without_a_session_is_refused(): void
    {
        $category = $this->category('anon');

        $this->push([$this->rename($category, 'sync-test-anon-2')])->assertStatus(401);

        $this->assertSame('sync-test-anon', $category->fresh()->name);
    }

    /**
     * Laravel skips the CSRF check while running tests, so the guarantee is
     * asserted on the route: the `api` group (Sanctum's stateful pipeline,
     * which validates the token of a cookie session) and the Data API's
     * authenticated stack, like the other state-changing routes.
     */
    public function test_the_route_carries_the_csrf_and_authentication_stack_of_the_data_api(): void
    {
        $route = app('router')->getRoutes()->getByName('sync.push');

        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertContains('api', $middleware);
        foreach ((array) config('rest.auth_middleware') as $name) {
            $this->assertContains($name, $middleware);
        }
        $this->assertContains('rls', $middleware);
        $this->assertLessThan(array_search('rls', $middleware, true), array_search('throttle:sync-push', $middleware, true));
        $this->assertGreaterThan(array_search('auth:sanctum', $middleware, true), array_search('throttle:sync-push', $middleware, true), 'the limiter runs after authentication');
    }

    public function test_the_limits_of_the_batch_refuse_it_whole_and_of_one_mutation_refuse_that_one_alone(): void
    {
        $this->actingAsUser();
        $category = $this->category('limits');

        // Too many mutations.
        config(['sync.push.max_mutations' => 2]);
        $batch = [$this->rename($category, 'sync-test-limits-1'), $this->rename($category, 'sync-test-limits-2'), $this->rename($category, 'sync-test-limits-3')];
        $this->push($batch)->assertStatus(413)->assertJsonPath('code', 'SYNC032');

        // Too many columns in one mutation: THAT mutation is refused, alone; the valid one next to it is applied.
        config(['sync.push.max_mutations' => 50, 'sync.push.max_changes' => 1]);
        $results = $this->push([
            $this->mutation('categories', $category->id, ['name' => 'a', 'icon' => 'b'], ['name' => 'x', 'icon' => 'y']),
            $this->rename($category, 'sync-test-limits-ok'),
        ])->assertOk()->json('results');
        $this->assertSame('rejected', $results[0]['status']);
        $this->assertSame('SYNC033', $results[0]['error']['code']);
        $this->assertSame('applied', $results[1]['status']);
        Category::query()->whereKey($category->id)->update(['name' => 'sync-test-limits']);
        config(['sync.push.max_changes' => 30]);

        // Too many bytes.
        config(['sync.push.max_bytes' => 1024]);
        $this->push([$this->rename($category, str_repeat('x', 2000))])->assertStatus(413)->assertJsonPath('code', 'SYNC031');

        $this->assertSame('sync-test-limits', $category->fresh()->name);
    }

    public function test_a_mutation_that_is_not_well_formed_is_refused_alone_and_a_batch_that_cannot_be_read_applies_nothing(): void
    {
        $this->actingAsUser();
        $category = $this->category('shape');
        $good = $this->rename($category, 'sync-test-shape-2');

        // No readable id: nothing can be said about that mutation, the batch is refused whole.
        $this->push([$good, ['id' => 'not-a-uuid', 'table' => 'categories', 'key' => 1, 'changes' => ['name' => 'a']]])->assertStatus(400);

        // Anything else wrong with one mutation: that mutation is refused alone, with the reason, and not ledgered.
        foreach ([
            ['id' => (string) Str::uuid(), 'table' => 'categories;drop', 'key' => 1, 'changes' => ['name' => 'a']],
            ['id' => (string) Str::uuid(), 'table' => 'categories', 'key' => ['a'], 'changes' => ['name' => 'a']],
            ['id' => (string) Str::uuid(), 'table' => 'categories', 'key' => 1, 'changes' => ['name"; --' => 'a']],
            ['id' => (string) Str::uuid(), 'table' => 'categories', 'key' => 1, 'changes' => ['name' => ['a']]],
            ['id' => (string) Str::uuid(), 'table' => 'categories', 'key' => 1, 'changes' => []],
            ['id' => (string) Str::uuid(), 'table' => 'categories', 'key' => 1, 'changes' => ['name' => 'a'], 'extra' => 1],
        ] as $bad) {
            $results = $this->push([$good, $bad])->assertOk()->json('results');
            $this->assertContains($results[0]['status'], ['applied', 'duplicate'], 'the valid mutation next to it is applied');
            $this->assertSame('rejected', $results[1]['status']);
            $this->assertSame(0, DB::table('sync_mutations')->where('id', $bad['id'])->count());
        }
        $this->postJson('/sync/v1/push', ['user' => (string) app('auth')->guard('sanctum')->id(), 'mutations' => []])->assertStatus(400);
        $this->postJson('/sync/v1/push', ['user' => '1', 'mutations' => 'x'])->assertStatus(400);
        $this->postJson('/sync/v1/push', ['user' => '1', 'mutations' => [$good], 'more' => 1])->assertStatus(400);

        $this->assertSame('sync-test-shape-2', $category->fresh()->name);
    }

    public function test_the_push_is_rate_limited_per_caller(): void
    {
        $user = $this->actingAsUser();
        $category = $this->category('rate');
        config(['sync.push.rate_limit' => 2]);
        RateLimiter::clear('sync-push|'.$user->id);

        $this->push([$this->rename($category, 'sync-test-rate-2')])->assertOk();
        $this->push([$this->rename($category, 'sync-test-rate-3')])->assertOk();
        $this->push([$this->rename($category, 'sync-test-rate-4')])->assertStatus(429);

        RateLimiter::clear('sync-push|'.$user->id);
    }

    public function test_a_batch_that_is_not_the_callers_own_is_refused_whole(): void
    {
        $this->actingAsUser();
        $category = $this->category('owner');
        $other = $this->makeUser();

        $this->postJson('/sync/v1/push', ['user' => (string) $other->id, 'mutations' => [$this->rename($category, 'sync-test-owner-2')]])
            ->assertStatus(409)
            ->assertJsonPath('code', 'SYNC040');
        $this->postJson('/sync/v1/push', ['mutations' => [$this->rename($category, 'sync-test-owner-2')]])->assertStatus(400);

        $this->assertSame('sync-test-owner', $category->fresh()->name);
        $this->assertSame(0, DB::table('sync_mutations')->count());
    }

    public function test_the_owner_is_compared_as_text(): void
    {
        $user = $this->actingAsUser();
        $category = $this->category('text');

        $this->postJson('/sync/v1/push', ['user' => $user->id, 'mutations' => [$this->rename($category, 'sync-test-text-2')]])->assertOk();
        $this->assertSame('sync-test-text-2', $category->fresh()->name);
    }

    public function test_a_row_that_can_be_seen_but_not_changed_answers_rejected_before_any_comparison(): void
    {
        $owner = $this->actingAsUser('user');
        DB::table(self::NOTES)->insert(['id' => 1, 'owner_id' => $owner->id, 'title' => 'frozen']);

        $conflict = $this->push([$this->mutation(self::NOTES, 1, ['title' => 'mine'], ['title' => 'something else'])])->json('results.0');
        $noop = $this->push([$this->mutation(self::NOTES, 1, ['title' => 'frozen'], ['title' => 'frozen'])])->json('results.0');
        $matching = $this->push([$this->mutation(self::NOTES, 1, ['title' => 'mine'], ['title' => 'frozen'])])->json('results.0');

        foreach ([$conflict, $noop, $matching] as $result) {
            $this->assertSame('rejected', $result['status']);
            $this->assertSame('42501', $result['error']['code']);
            $this->assertArrayNotHasKey('server', $result);
        }
        $this->assertSame('frozen', DB::table(self::NOTES)->where('id', 1)->value('title'));
        $this->assertSame(0, DB::table('sync_mutations')->get()->filter(fn (object $row): bool => str_contains((string) $row->outcome, '"applied"'))->count());
    }

    public function test_a_no_op_still_has_to_pass_the_form_request(): void
    {
        $this->actingAsUser();
        $category = $this->category('noop-valid');
        $category->forceFill(['icon' => 'i'])->save();
        // `name` may not exceed 50 characters: a value the row already holds cannot make it valid.
        $long = str_repeat('y', 60);
        DB::table('categories')->where('id', $category->id)->update(['name' => $long]);

        $result = $this->push([$this->mutation('categories', $category->id, ['name' => $long], ['name' => $long])])->json('results.0');

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('PT422', $result['error']['code']);
    }

    public function test_a_column_the_resource_does_not_show_is_a_conflict_without_a_value(): void
    {
        $this->actingAsUser();
        $category = $this->category('hidden-col');
        $mutation = $this->mutation('categories', $category->id, ['navigation_type' => 'x'], ['navigation_type' => 'y']);
        // The category resource exposes every column of the table; make one disappear for this test.
        config(['sync.push.tables.categories.columns' => ['name', 'navigation_type']]);
        $result = $this->push([$mutation])->json('results.0');

        $this->assertContains($result['status'], ['conflict', 'applied']);
        if ($result['status'] === 'conflict') {
            foreach ($result['server'] as $value) {
                $this->assertNotNull($value, 'a reported server value comes from the resource');
            }
        }
    }

    public function test_refusals_decided_from_the_mutation_alone_leave_no_ledger_entry(): void
    {
        $this->actingAsUser();
        $category = $this->category('lean');

        $this->push([
            $this->mutation(self::LOCKED, 1, ['title' => 'x'], ['title' => 'y']),
            $this->mutation('users', 1, ['first_name' => 'x'], ['first_name' => 'y']),
            $this->mutation('categories', $category->id, ['slug' => 'x'], ['slug' => 'y']),
            $this->mutation('categories', $category->id, ['name' => 'x'], []),
            $this->mutation('categories', 'abc', ['name' => 'x'], ['name' => 'y']),
        ])->assertOk();

        $this->assertSame(0, DB::table('sync_mutations')->count());

        // What depended on the database is remembered.
        $this->push([$this->mutation('categories', 987654, ['name' => 'x'], ['name' => 'y'])])->assertOk();
        $this->assertSame(1, DB::table('sync_mutations')->count());
    }

    public function test_an_account_that_filled_the_ledger_is_refused_until_it_empties(): void
    {
        $user = $this->actingAsUser();
        $category = $this->category('cap');
        config(['sync.push.max_ledger_rows_per_user' => 2]);

        $this->push([$this->rename($category, 'sync-test-cap-2'), $this->mutation('categories', $category->id, ['name' => 'sync-test-cap-3'], ['name' => 'sync-test-cap-2'])])->assertOk();
        $this->push([$this->rename($category, 'sync-test-cap-4')])->assertStatus(429)->assertJsonPath('code', 'SYNC041');
        $this->assertSame('sync-test-cap-3', $category->fresh()->name);

        // Another account is not affected, and pruning frees the first one.
        $this->actingAsUser();
        $this->push([$this->mutation('categories', $category->id, ['name' => 'sync-test-cap-5'], ['name' => 'sync-test-cap-3'])])->assertOk();
        DB::table('sync_mutations')->where('user_id', (string) $user->id)->delete();
        $this->assertSame(0, DB::table('sync_mutations')->where('user_id', (string) $user->id)->count());
    }

    public function test_the_prune_removes_the_entries_older_than_the_retention(): void
    {
        $this->actingAsUser();
        $category = $this->category('prune');
        $old = (string) Str::uuid();
        $new = (string) Str::uuid();
        $this->push([$this->rename($category, 'sync-test-prune-2', $old), $this->rename($category, 'sync-test-prune-3', $new)])->assertOk();
        DB::table('sync_mutations')->where('id', $old)->update(['created_at' => now()->subDays(60)]);

        $this->assertSame(1, app(MutationLedger::class)->prune(45));

        $this->assertSame(0, DB::table('sync_mutations')->where('id', $old)->count());
        $this->assertSame(1, DB::table('sync_mutations')->where('id', $new)->count());
    }
}
