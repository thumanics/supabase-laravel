<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use App\Models\Category;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use SupabaseLaravel\Sync\Reserve\IdBlocks;

/**
 * POST /sync/v1/reserve: blocks of ids taken from the table's own sequence.
 */
class SyncReserveTest extends OfflineWriteTestCase
{
    public function test_a_block_is_taken_from_the_sequence_and_recorded_for_the_caller(): void
    {
        $user = $this->actingAsUser();
        $before = $this->lastSequenceValue();

        $response = $this->reserve('categories', 5)->assertOk();

        $ids = $response->json('ids');
        $this->assertCount(5, $ids);
        $this->assertCount(5, array_unique($ids));
        $this->assertGreaterThanOrEqual($before, min($ids));
        $this->assertSame((string) $user->id, $response->json('user'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $block = DB::table('sync_id_blocks')->first();
        $this->assertSame((string) $user->id, $block->user_id);
        $this->assertSame('categories', $block->table_name);
        $this->assertSame('{}', $block->used_ids);
        $this->assertGreaterThan(now()->addDays(30)->timestamp, strtotime($block->expires_at));
    }

    public function test_an_online_insert_after_a_reservation_never_gets_a_reserved_id(): void
    {
        $this->actingAsUser();
        $ids = $this->reserved(10);

        $created = [];
        for ($i = 0; $i < 3; $i++) {
            $created[] = $this->postJson('/rest/v1/categories', ['name' => 'sync-test-online-'.$i], ['Prefer' => 'return=representation'])->assertStatus(201)->json('0.id');
        }

        $this->assertSame([], array_intersect($created, $ids));
        $this->assertGreaterThan(max($ids), min($created), 'the sequence had already moved past the block');
    }

    public function test_two_connections_drawing_at_once_never_get_the_same_id_even_when_one_rolls_back(): void
    {
        $sequence = 'categories_id_seq';
        $a = DB::connection('writer_a');
        $b = DB::connection('writer_b');
        $a->beginTransaction();
        $b->beginTransaction();

        $drawn = [];
        $burnt = [];
        for ($i = 0; $i < 10; $i++) {
            $drawn[] = (int) $a->scalar("select nextval('{$sequence}')");
            $burnt[] = (int) $b->scalar("select nextval('{$sequence}')");
        }
        $a->commit();
        $b->rollBack();

        $this->assertCount(20, array_unique([...$drawn, ...$burnt]));

        // What the rolled back transaction took is burnt: the next id is past it.
        $this->actingAsUser();
        $next = $this->reserved(1)[0];
        $this->assertGreaterThan(max([...$drawn, ...$burnt]), $next);
    }

    public function test_two_accounts_get_disjoint_blocks(): void
    {
        $this->actingAsUser();
        $first = $this->reserved(20);
        $this->actingAsUser();
        $second = $this->reserved(20);

        $this->assertSame([], array_intersect($first, $second));
    }

    public function test_the_caps_refuse_and_leave_the_sequence_and_the_table_alone(): void
    {
        $this->actingAsUser();

        config(['sync.reserve.max_block' => 5]);
        $this->reserve('categories', 6)->assertStatus(413)->assertJsonPath('code', 'SYNC034');
        $this->reserve('categories', 0)->assertStatus(400);

        config(['sync.reserve.max_outstanding' => 8]);
        $this->reserve('categories', 5)->assertOk();
        $mark = $this->lastSequenceValue();
        $this->reserve('categories', 4)->assertStatus(429)->assertJsonPath('code', 'SYNC060');

        config(['sync.reserve.max_outstanding' => 500, 'sync.reserve.max_per_day' => 7]);
        $this->reserve('categories', 3)->assertStatus(429)->assertJsonPath('code', 'SYNC062');

        $this->assertSame($mark, $this->lastSequenceValue(), 'a refused request does not burn the sequence');
        $this->assertSame(1, DB::table('sync_id_blocks')->count());
    }

    public function test_small_requests_are_rounded_up_and_the_number_of_live_blocks_is_capped(): void
    {
        $this->actingAsUser();
        config(['sync.reserve.min_block' => 10, 'sync.reserve.max_blocks' => 2]);

        $this->assertCount(10, $this->reserved(1));
        $this->assertCount(12, $this->reserved(12));
        $mark = $this->lastSequenceValue();
        $this->reserve('categories', 1)->assertStatus(429)->assertJsonPath('code', 'SYNC060');

        $this->assertSame($mark, $this->lastSequenceValue());
        $this->assertSame(2, DB::table('sync_id_blocks')->count());

        // An expired block no longer counts.
        DB::table('sync_id_blocks')->update(['expires_at' => now()->subMinute()]);
        $this->reserve('categories', 1)->assertOk();
    }

    public function test_the_lookups_are_indexed_by_account_and_table(): void
    {
        $indexes = DB::select("select indexdef from pg_indexes where tablename = 'sync_id_blocks'");

        $this->assertStringContainsString('(user_id, table_name)', implode(' ', array_column($indexes, 'indexdef')));
    }

    public function test_the_caps_are_per_account(): void
    {
        config(['sync.reserve.max_outstanding' => 5]);
        $this->actingAsUser();
        $this->reserve('categories', 5)->assertOk();
        $this->actingAsUser();
        $this->reserve('categories', 5)->assertOk();
    }

    public function test_an_id_is_spent_once_and_only_by_its_owner(): void
    {
        $owner = $this->actingAsUser();
        $ids = $this->reserved(3);
        $blocks = app(IdBlocks::class);

        $this->assertFalse($blocks->spend((string) ($owner->id + 1000), 'categories', $ids[0]), 'somebody else');
        $this->assertFalse($blocks->spend((string) $owner->id, 'countries', $ids[0]), 'another table');
        $this->assertFalse($blocks->spend((string) $owner->id, 'categories', max($ids) + 1000), 'never reserved');
        $this->assertTrue($blocks->spend((string) $owner->id, 'categories', $ids[0]));
        $this->assertFalse($blocks->spend((string) $owner->id, 'categories', $ids[0]), 'once');
    }

    public function test_two_connections_spending_the_same_id_are_serialised(): void
    {
        $owner = $this->actingAsUser();
        $ids = $this->reserved(1);
        $user = (string) $owner->id;

        $a = DB::connection('writer_a');
        $a->beginTransaction();
        $a->update('update sync_id_blocks set used_ids = array_append(used_ids, ?::bigint) where user_id = ?', [$ids[0], $user]);

        DB::statement("set lock_timeout = '300ms'");
        try {
            app(IdBlocks::class)->spend($user, 'categories', $ids[0]);
            $this->fail('the second spender must wait for the first');
        } catch (QueryException) {
            // Waited for the row lock of the first transaction.
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        $a->commit();
        DB::statement("set lock_timeout = '0'");

        $this->assertFalse(app(IdBlocks::class)->spend($user, 'categories', $ids[0]), 'after the first committed, the id is spent');
    }

    public function test_expired_blocks_are_refused_pruned_and_their_ids_never_come_back(): void
    {
        $owner = $this->actingAsUser();
        $old = $this->reserved(3);
        DB::table('sync_id_blocks')->update(['expires_at' => now()->subMinute()]);

        $this->assertFalse(app(IdBlocks::class)->spend((string) $owner->id, 'categories', $old[0]));
        $this->assertSame(0, app(IdBlocks::class)->outstanding((string) $owner->id, 'categories'));

        $this->assertSame(1, app(IdBlocks::class)->prune());
        $this->assertSame(0, DB::table('sync_id_blocks')->count());

        $fresh = $this->reserved(3);
        $this->assertSame([], array_intersect($old, $fresh));
        $this->assertGreaterThan(max($old), min($fresh), 'burnt, never reused');
    }

    public function test_the_prune_command_removes_expired_blocks(): void
    {
        $this->actingAsUser();
        $this->reserved(2);
        DB::table('sync_id_blocks')->update(['expires_at' => now()->subDay()]);

        $this->artisan('sync:prune')->assertSuccessful();

        $this->assertSame(0, DB::table('sync_id_blocks')->count());
    }

    public function test_only_tables_that_accept_creations_with_an_integer_sequence_key_are_offered(): void
    {
        $this->actingAsUser();
        $mark = $this->lastSequenceValue();

        $this->reserve('countries', 1)->assertStatus(403)->assertJsonPath('code', 'SYNC021');
        $this->reserve(self::NOTES, 1)->assertStatus(403)->assertJsonPath('code', 'SYNC021');
        $this->reserve('users', 1)->assertStatus(404);
        $this->reserve('nothing_here', 1)->assertStatus(404);
        $this->reserve(self::ITEMS, 1)->assertStatus(422)->assertJsonPath('code', 'SYNC061');
        $this->postJson('/sync/v1/reserve', ['table' => 'categories;drop', 'count' => 1])->assertStatus(400);
        $this->postJson('/sync/v1/reserve', ['table' => 'categories', 'count' => '5'])->assertStatus(400);
        $this->postJson('/sync/v1/reserve', ['table' => 'categories', 'count' => 5, 'user' => 1])->assertStatus(400);
        $this->postJson('/sync/v1/reserve', ['count' => 5])->assertStatus(400);

        $this->assertSame($mark, $this->lastSequenceValue());
        $this->assertSame(0, DB::table('sync_id_blocks')->count());
    }

    public function test_an_account_that_may_not_create_rows_gets_no_ids_and_the_sequence_does_not_move(): void
    {
        $this->actingAsUser('user');
        $mark = $this->lastSequenceValue();

        $this->reserve('categories', 3)->assertStatus(403);

        $this->assertSame($mark, $this->lastSequenceValue());
        $this->assertSame(0, DB::table('sync_id_blocks')->count());
    }

    public function test_a_visitor_and_a_blocked_account_get_nothing(): void
    {
        $this->reserve('categories', 3)->assertStatus(401);

        $user = $this->actingAsUser();
        $user->forceFill(['is_blocked' => true])->save();
        $this->reserve('categories', 3)->assertStatus(403);

        $this->assertSame(0, DB::table('sync_id_blocks')->count());
    }

    public function test_blocks_cannot_be_listed_and_the_endpoint_is_rate_limited_per_caller(): void
    {
        $user = $this->actingAsUser();
        $this->getJson('/sync/v1/reserve')->assertStatus(405);

        config(['sync.reserve.rate_limit' => 2]);
        RateLimiter::clear('sync-reserve|'.$user->id);
        $this->reserve('categories', 1)->assertOk();
        $this->reserve('categories', 1)->assertOk();
        $this->reserve('categories', 1)->assertStatus(429);
        RateLimiter::clear('sync-reserve|'.$user->id);
    }

    public function test_the_route_carries_the_authentication_stack_and_a_limiter_after_it(): void
    {
        $route = app('router')->getRoutes()->getByName('sync.reserve');

        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        foreach ((array) config('rest.auth_middleware') as $name) {
            $this->assertContains($name, $middleware);
        }
        $this->assertGreaterThan(array_search('auth:sanctum', $middleware, true), array_search('throttle:sync-reserve', $middleware, true));
        $this->assertNotNull(Category::query()->getModel());
    }
}
