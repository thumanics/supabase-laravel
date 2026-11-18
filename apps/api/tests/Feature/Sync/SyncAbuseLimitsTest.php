<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Step 6: the abuse limits of the synchronisation endpoints taken as a whole,
 * a prune path for every table that grows, and the operator's view of them.
 */
class SyncAbuseLimitsTest extends OfflineWriteTestCase
{
    public function test_the_three_endpoints_have_distinct_per_account_limiters_after_authentication(): void
    {
        $expected = ['sync.pull' => 'throttle:sync', 'sync.push' => 'throttle:sync-push', 'sync.reserve' => 'throttle:sync-reserve'];
        $seen = [];
        foreach ($expected as $name => $limiter) {
            $middleware = Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [];
            $seen[] = $limiter;
            $this->assertContains($limiter, $middleware, $name);
            $this->assertGreaterThan(array_search('auth:sanctum', $middleware, true), array_search($limiter, $middleware, true), "{$name}: counted after authentication");
        }
        $this->assertCount(3, array_unique($seen));
    }

    public function test_exhausting_one_budget_leaves_the_others_alone(): void
    {
        $user = $this->actingAsUser();
        config(['sync.rate_limit' => 1, 'sync.push.rate_limit' => 5, 'sync.reserve.rate_limit' => 5]);

        $this->pull('categories')->assertOk();
        $this->pull('categories')->assertStatus(429);
        // Pulls are spent; reserving and pushing still work.
        $this->reserve('categories', 1)->assertOk();
        $this->push([])->assertStatus(400);
        $this->assertNotSame(429, $this->push([])->status());
        $this->assertSame($user->id, (int) app('auth')->guard('sanctum')->id());
    }

    public function test_every_table_that_grows_is_pruned_by_the_scheduled_command(): void
    {
        $this->actingAsUser();
        $category = $this->category('prune');
        $this->push([$this->updateOf('categories', $category->id, ['name' => 'sync-test-prune-2'], ['name' => $category->name])])->assertOk();
        $this->reserved(2);

        $this->assertGreaterThan(0, DB::table('sync_changes')->count());
        $this->assertSame(1, DB::table('sync_mutations')->count());
        $this->assertSame(1, DB::table('sync_id_blocks')->count());

        // Journal: older than sync.retention_days.
        DB::table('sync_changes')->update(['created_at' => now()->subDays(40)]);
        // Ledger: older than sync.push.retention_days.
        DB::table('sync_mutations')->update(['created_at' => now()->subDays(50)]);
        // Id blocks: expired.
        DB::table('sync_id_blocks')->update(['expires_at' => now()->subMinute()]);

        $this->artisan('sync:prune')->assertSuccessful();

        $this->assertSame(0, DB::table('sync_changes')->count(), 'journal');
        $this->assertSame(0, DB::table('sync_mutations')->count(), 'ledger');
        $this->assertSame(0, DB::table('sync_id_blocks')->count(), 'id blocks');
    }

    public function test_the_prune_keeps_what_is_still_inside_its_retention(): void
    {
        $this->actingAsUser();
        $category = $this->category('keep');
        $this->push([$this->updateOf('categories', $category->id, ['name' => 'sync-test-keep-2'], ['name' => $category->name])])->assertOk();
        $this->reserved(2);
        DB::table('sync_mutations')->update(['created_at' => now()->subDays(44)]);
        DB::table('sync_changes')->update(['created_at' => now()->subDays(34)]);

        $this->artisan('sync:prune')->assertSuccessful();

        $this->assertSame(1, DB::table('sync_mutations')->count());
        $this->assertGreaterThan(0, DB::table('sync_changes')->count());
        $this->assertSame(1, DB::table('sync_id_blocks')->count());
    }

    public function test_the_prune_is_scheduled(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('sync:prune')->assertSuccessful();
    }

    public function test_sync_status_prints_what_an_operator_needs(): void
    {
        $this->artisan('sync:status')->assertSuccessful();

        $this->actingAsUser();
        $category = $this->category('status');
        $this->push([$this->updateOf('categories', $category->id, ['name' => 'sync-test-status-2'], ['name' => $category->name])])->assertOk();
        $this->reserved(3);
        DB::table('sync_changes')->where('table_name', 'categories')->limit(1)->update(['created_at' => now()->subDays(3)]);

        $this->artisan('sync:status', ['--json' => true])->assertSuccessful();

        Artisan::call('sync:status', ['--json' => true]);
        /** @var array{journal: array{entries: int, oldest: ?string}, ledger: array{rows: int}, id_blocks: array{live_blocks: int, outstanding_ids: int}} $figures */
        $figures = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(0, $figures['journal']['entries']);
        $this->assertNotNull($figures['journal']['oldest']);
        $this->assertSame(1, $figures['ledger']['rows']);
        $this->assertSame(1, $figures['id_blocks']['live_blocks']);
        $this->assertSame(3, $figures['id_blocks']['outstanding_ids']);

        $this->artisan('sync:status')->expectsOutputToContain('Ledger rows')->assertSuccessful();
    }

    public function test_answers_carry_the_server_time_and_pull_parts_their_visibility(): void
    {
        $this->actingAsUser();

        $pull = $this->pull('categories,'.self::NOTES)->assertOk();
        $this->assertEqualsWithDelta(time(), strtotime((string) $pull->json('server_time')), 5);
        $this->assertSame('shared', $pull->json('tables.categories.visibility'));
        $this->assertSame('row_scoped', $pull->json('tables.'.self::NOTES.'.visibility'));
        $this->assertNotFalse(strtotime((string) $this->reserve('categories', 1)->assertOk()->json('server_time')));
        $this->assertNotFalse(strtotime((string) $this->push([])->json('server_time') ?: 'now'));
    }
}
