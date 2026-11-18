<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use App\Models\Category;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Sync\Push\PushService;
use SupabaseLaravel\Sync\Push\PushTables;

/**
 * Step 5: the per-column merge of `POST /sync/v1/push` (`merge: fields`, the
 * pilot table `categories`), its groups and overrides, and what stays as it was
 * (`strict`, `last_write_wins`, authorization before comparison).
 */
class SyncPushMergeTest extends OfflineWriteTestCase
{
    /**
     * A category with an icon and an order, plus the mutation of a device that changed `name`, `icon` and `order`.
     *
     * @return array{0: Category, 1: array<string, mixed>}
     */
    private function edited(string $label, int $wantedOrder = 7): array
    {
        $category = $this->category($label);
        $category->forceFill(['icon' => 'i-base', 'order' => 5])->save();
        $mutation = $this->updateOf(
            'categories',
            $category->id,
            ['name' => 'sync-test-'.$label.'-mine', 'icon' => 'i-mine', 'order' => $wantedOrder],
            ['name' => 'sync-test-'.$label, 'icon' => 'i-base', 'order' => 5],
        );

        return [$category, $mutation];
    }

    public function test_the_three_cases_of_a_column_in_one_mutation(): void
    {
        $this->actingAsUser();
        [$category, $mutation] = $this->edited('three');
        // The server changed the name (a real conflict) and put the order where the device wants it (a no-op).
        $category->forceFill(['name' => 'sync-test-three-theirs', 'order' => 7])->save();
        $cursor = $this->drain('categories', null);

        $result = $this->push([$mutation])->assertOk()->json('results.0');

        $this->assertSame('merged', $result['status']);
        $this->assertSame(['icon'], $result['applied'], 'untouched on the server: applied');
        $this->assertSame(['order'], $result['unchanged'], 'already at the wanted value: nothing to write');
        $this->assertSame(['name'], array_keys($result['conflicts']), 'changed on both sides: a conflict of that column only');
        $this->assertSame(['mine' => 'sync-test-three-mine', 'server' => 'sync-test-three-theirs', 'exposed' => true], $result['conflicts']['name']);
        $this->assertSame('i-mine', $result['row']['icon']);
        $this->assertSame('sync-test-three-theirs', $result['row']['name']);

        $fresh = $category->fresh();
        $this->assertSame('i-mine', $fresh->icon);
        $this->assertSame('sync-test-three-theirs', $fresh->name);
        $this->assertSame(7, (int) $fresh->order);

        // The journal got the change of what was written, once; the other devices pull the merged row.
        $updates = array_filter($this->journal('categories'), fn (object $entry): bool => $entry->op === 'U' && $entry->row_key === (string) $category->id);
        $this->assertGreaterThanOrEqual(2, count($updates), 'one for the direct write of the test, one for the merge');
        $pulled = collect($this->pull('categories', $cursor)->json('tables.categories.upserts'))->firstWhere('id', $category->id);
        $this->assertSame('i-mine', $pulled['icon']);
        $this->assertSame('sync-test-three-theirs', $pulled['name']);
    }

    public function test_the_row_answered_has_the_shape_of_a_row_of_the_pull_and_a_device_builds_its_mutation_from_it(): void
    {
        $this->actingAsUser();
        $category = $this->category('shape');
        $category->forceFill(['icon' => 'i-base', 'order' => 5])->save();
        $collected = [];
        $cursor = $this->drain('categories', null, $collected);
        $pulled = collect($collected['categories'])->firstWhere('id', $category->id);
        $this->assertArrayHasKey('display_name', $pulled, 'the Resource computes attributes the table does not have');

        // The device edits the row it pulled: its base is what the pull showed.
        $mutation = $this->updateOf('categories', $category->id, ['name' => 'sync-test-shape-mine', 'icon' => 'i-mine'], ['name' => $pulled['name'], 'icon' => $pulled['icon']]);
        $category->forceFill(['name' => 'sync-test-shape-theirs'])->save();

        $result = $this->push([$mutation])->assertOk()->json('results.0');

        $this->assertSame('merged', $result['status']);
        $this->assertSame(array_keys($pulled), array_keys($result['row']), 'the same keys as a pulled row, computed ones included');
        $this->assertSame($result['row']['display_name'], collect($this->pull('categories', $cursor)->json('tables.categories.upserts'))->firstWhere('id', $category->id)['display_name']);
    }

    public function test_when_nothing_can_be_written_the_answer_is_a_conflict_that_carries_the_columns(): void
    {
        $this->actingAsUser();
        [$category, $mutation] = $this->edited('none');
        $category->forceFill(['name' => 'sync-test-none-theirs', 'icon' => 'i-theirs', 'order' => 9])->save();

        $result = $this->push([$mutation])->assertOk()->json('results.0');

        $this->assertSame('conflict', $result['status']);
        $this->assertSame(['name', 'icon', 'order'], $result['columns']);
        $this->assertSame(['name', 'icon', 'order'], array_keys($result['conflicts']));
        $this->assertSame('i-theirs', $result['conflicts']['icon']['server']);
        $this->assertSame('i-theirs', $category->fresh()->icon);
    }

    public function test_a_group_conflicts_as_a_whole(): void
    {
        $this->actingAsUser();
        config(['sync.push.tables.categories.groups' => [['name', 'icon']]]);
        [$category, $mutation] = $this->edited('group', 9);
        // Only the name moved on the server: the icon, grouped with it, may not go alone.
        $category->forceFill(['name' => 'sync-test-group-theirs'])->save();

        $result = $this->push([$mutation])->assertOk()->json('results.0');

        $this->assertSame('merged', $result['status']);
        $this->assertSame(['order'], $result['applied']);
        $this->assertSame(['name', 'icon'], array_keys($result['conflicts']));
        $fresh = $category->fresh();
        $this->assertSame('i-base', $fresh->icon, 'the member that did not conflict is not written either');
        $this->assertSame(9, (int) $fresh->order);

        // A group the mutation only partly touches: its member that is changed still follows the rule.
        $other = $this->category('group-2');
        $other->forceFill(['icon' => 'a'])->save();
        $partial = $this->updateOf('categories', $other->id, ['icon' => 'b'], ['icon' => 'a']);
        $this->assertSame('applied', $this->push([$partial])->json('results.0.status'));
    }

    public function test_the_table_is_strict_unless_it_opts_in_and_a_column_can_be_strict_inside_a_merging_table(): void
    {
        $this->actingAsUser();

        // Not opted in (the default of a table without `merge`): all or nothing.
        config(['sync.push.tables.categories.merge' => 'strict']);
        [$category, $mutation] = $this->edited('strict');
        $category->forceFill(['name' => 'sync-test-strict-theirs'])->save();
        $strict = $this->push([$mutation])->json('results.0');
        $this->assertSame('conflict', $strict['status']);
        $this->assertSame(['name'], $strict['columns']);
        $this->assertArrayNotHasKey('conflicts', $strict);
        $this->assertSame('i-base', $category->fresh()->icon);

        config(['sync.push.tables.categories.merge' => null]);
        $absent = $this->push([$this->updateOf('categories', $category->id, ['name' => 'x', 'icon' => 'y'], ['name' => 'z', 'icon' => 'i-base'])])->json('results.0');
        $this->assertSame('conflict', $absent['status'], 'no `merge` key at all is strict');
        $this->assertSame('i-base', $category->fresh()->icon);

        // A merging table with one strict column: a conflict on it takes everything back.
        config(['sync.push.tables.categories.merge' => 'fields', 'sync.push.tables.categories.merge_columns' => ['name' => 'strict']]);
        [$second, $again] = $this->edited('strict-column');
        $second->forceFill(['name' => 'sync-test-strict-column-theirs'])->save();
        $whole = $this->push([$again])->json('results.0');
        $this->assertSame('conflict', $whole['status']);
        $this->assertArrayNotHasKey('conflicts', $whole);
        $this->assertSame('i-base', $second->fresh()->icon);

        // The same column is merged when the conflict is on another one.
        $second->forceFill(['name' => 'sync-test-strict-column', 'order' => 8])->save();
        $merged = $this->push([$this->updateOf('categories', $second->id, ['name' => 'sync-test-strict-column-2', 'order' => 9], ['name' => 'sync-test-strict-column', 'order' => 5])])->json('results.0');
        $this->assertSame('merged', $merged['status'], 'order moved on the server and is merged; name was not touched there and goes');
        $this->assertSame(['name'], $merged['applied']);
    }

    public function test_last_write_wins_is_unchanged(): void
    {
        $this->actingAsUser();
        config(['sync.push.tables.categories.last_write_wins' => ['icon']]);
        [$category, $mutation] = $this->edited('lww');
        $category->forceFill(['name' => 'sync-test-lww-theirs', 'icon' => 'i-theirs'])->save();

        $result = $this->push([$mutation])->json('results.0');

        $this->assertSame('merged', $result['status']);
        $this->assertContains('icon', $result['applied'], 'no check for that column: the last one wins');
        $this->assertSame('i-mine', $category->fresh()->icon);
        $this->assertSame('sync-test-lww-theirs', $category->fresh()->name);

        config(['sync.push.tables.categories.last_write_wins' => true]);
        $all = $this->push([$this->updateOf('categories', $category->id, ['name' => 'sync-test-lww-final'], ['name' => 'whatever'])])->json('results.0');
        $this->assertSame('applied', $all['status']);
    }

    public function test_a_partial_update_the_validation_rejects_applies_nothing(): void
    {
        $this->actingAsUser();
        $category = $this->category('invalid');
        $category->forceFill(['icon' => 'i-base', 'order' => 5])->save();
        $cursor = $this->drain('categories', null);
        // `order` moved on the server (a conflict); the name that could go is too long for the Form Request.
        $mutation = $this->updateOf('categories', $category->id, ['name' => str_repeat('x', 60), 'order' => 7], ['name' => 'sync-test-invalid', 'order' => 4]);

        $result = $this->push([$mutation])->assertOk()->json('results.0');

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('PT422', $result['error']['code']);
        $this->assertArrayNotHasKey('conflicts', $result);
        $fresh = $category->fresh();
        $this->assertSame('sync-test-invalid', $fresh->name);
        $this->assertSame(5, (int) $fresh->order);
        $this->assertSame([], $this->pull('categories', $cursor)->json('tables.categories.upserts'));
    }

    public function test_a_replay_of_a_merged_mutation_applies_nothing_and_rebuilds_the_values(): void
    {
        $this->actingAsUser();
        [$category, $mutation] = $this->edited('replay');
        $category->forceFill(['name' => 'sync-test-replay-theirs'])->save();
        $first = $this->push([$mutation])->json('results.0');
        $this->assertSame('merged', $first['status']);

        // The ledger kept the verdict: no value, no row.
        $stored = (string) DB::table('sync_mutations')->where('id', $mutation['id'])->value('outcome');
        $this->assertStringContainsString('merged', $stored);
        foreach (['i-mine', 'i-base', 'replay-theirs', 'replay-mine'] as $leak) {
            $this->assertStringNotContainsString($leak, $stored);
        }

        // Someone moves things on meanwhile.
        $category->forceFill(['name' => 'sync-test-replay-theirs-2', 'icon' => 'i-later'])->save();
        $before = count($this->journal('categories'));

        $again = $this->push([$mutation])->json('results.0');

        $this->assertSame('duplicate', $again['status']);
        $outcome = $again['outcome'];
        $this->assertSame('merged', $outcome['status']);
        $this->assertSame(['icon', 'order'], $outcome['applied']);
        $this->assertSame('sync-test-replay-theirs-2', $outcome['conflicts']['name']['server'], 'read again, not remembered');
        $this->assertSame('i-later', $outcome['row']['icon']);
        $this->assertSame('i-later', $category->fresh()->icon, 'nothing was applied a second time');
        $this->assertSame($before, count($this->journal('categories')));
        $this->assertSame(1, DB::table('sync_mutations')->where('id', $mutation['id'])->count());
    }

    public function test_a_replay_after_the_caller_lost_access_shows_nothing_of_the_row(): void
    {
        Schema::table(self::ITEMS, function (Blueprint $table): void {
            $table->string('note')->nullable();
        });
        config(['sync.push.tables.'.self::ITEMS.'.columns' => ['name', 'note'], 'sync.push.tables.'.self::ITEMS.'.merge' => 'fields']);
        $owner = $this->actingAsUser('user');
        $other = $this->makeUser();
        DB::table(self::ITEMS)->insert(['id' => $uuid = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', 'owner_id' => $owner->id, 'name' => 'theirs', 'note' => 'old', 'created_at' => now(), 'updated_at' => now()]);
        $mutation = $this->updateOf(self::ITEMS, $uuid, ['name' => 'mine', 'note' => 'new'], ['name' => 'before', 'note' => 'old']);

        $first = $this->push([$mutation])->json('results.0');
        $this->assertSame('merged', $first['status']);
        $this->assertSame(['note'], $first['applied']);

        DB::table(self::ITEMS)->where('id', $uuid)->update(['owner_id' => $other->id, 'name' => 'classified']);
        $again = $this->push([$mutation])->json('results.0');

        $this->assertSame('duplicate', $again['status']);
        $this->assertSame('merged', $again['outcome']['status']);
        $this->assertNull($again['outcome']['row']);
        $this->assertSame(['mine', null, false], [$again['outcome']['conflicts']['name']['mine'], $again['outcome']['conflicts']['name']['server'], $again['outcome']['conflicts']['name']['exposed']]);
        $this->assertStringNotContainsString('classified', (string) json_encode($again));
    }

    public function test_a_caller_who_may_see_but_not_change_a_row_is_rejected_before_any_comparison(): void
    {
        config(['sync.push.tables.'.self::NOTES.'.merge' => 'fields']);
        $owner = $this->actingAsUser('user');
        DB::table(self::NOTES)->insert(['id' => 1, 'owner_id' => $owner->id, 'title' => 'frozen', 'secret' => 'hush']);

        $result = $this->push([$this->updateOf(self::NOTES, 1, ['title' => 'mine'], ['title' => 'other'])])->json('results.0');

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('42501', $result['error']['code']);
        foreach (['conflicts', 'server', 'applied', 'row'] as $key) {
            $this->assertArrayNotHasKey($key, $result);
        }
        $this->assertStringNotContainsString('hush', (string) json_encode($result));
    }

    public function test_a_conflict_never_carries_a_column_the_resource_hides(): void
    {
        config(['sync.push.tables.'.self::NOTES.'.merge' => 'fields']);
        $owner = $this->actingAsUser('user');
        DB::table(self::NOTES)->insert(['id' => 1, 'owner_id' => $owner->id, 'title' => 'theirs', 'secret' => 'hush']);

        // A hidden column is not writable: refused whole, before any comparison.
        $hidden = $this->push([$this->updateOf(self::NOTES, 1, ['title' => 'mine', 'secret' => 'x'], ['title' => 'before', 'secret' => 'guess'])])->json('results.0');
        $this->assertSame('rejected', $hidden['status']);
        $this->assertStringNotContainsString('hush', (string) json_encode($hidden));

        $result = $this->push([$this->updateOf(self::NOTES, 1, ['title' => 'mine'], ['title' => 'before'])])->assertOk()->json('results.0');
        $this->assertSame('conflict', $result['status']);
        $this->assertSame(['mine' => 'mine', 'server' => 'theirs', 'exposed' => true], $result['conflicts']['title']);
        $this->assertStringNotContainsString('hush', (string) json_encode($result));
        $this->assertSame('hush', DB::table(self::NOTES)->where('id', 1)->value('secret'));
    }

    public function test_a_row_the_caller_cannot_see_is_gone_whatever_the_merge_policy(): void
    {
        config(['sync.push.tables.'.self::NOTES.'.merge' => 'fields']);
        $owner = $this->makeUser();
        $this->actingAsUser('user');
        DB::table(self::NOTES)->insert(['id' => 1, 'owner_id' => $owner->id, 'title' => 'private']);

        $result = $this->push([$this->updateOf(self::NOTES, 1, ['title' => 'x'], ['title' => 'y'])])->json('results.0');

        $this->assertSame('gone', $result['status']);
        $this->assertArrayNotHasKey('conflicts', $result);
    }

    public function test_the_detail_is_never_cut_below_what_a_mutation_may_change(): void
    {
        $this->actingAsUser();
        config(['sync.push.max_conflicts' => 1, 'sync.push.max_changes' => 3]);
        [$category, $mutation] = $this->edited('bound');
        $category->forceFill(['name' => 'sync-test-bound-theirs', 'icon' => 'i-theirs', 'order' => 9])->save();

        $result = $this->push([$mutation])->json('results.0');

        $this->assertSame(['name', 'icon', 'order'], $result['columns']);
        $this->assertSame(['name', 'icon', 'order'], array_keys($result['conflicts']), 'no conflicting column is left out of the detail');
    }

    public function test_a_group_or_an_override_naming_a_column_that_cannot_be_pushed_makes_the_table_strict_and_warns_once(): void
    {
        Log::spy();
        $this->actingAsUser();
        config(['sync.push.tables.categories.groups' => [['name', 'not_a_column']]]);
        [$category, $mutation] = $this->edited('unsound');
        $category->forceFill(['name' => 'sync-test-unsound-theirs'])->save();

        $first = $this->push([$mutation])->json('results.0');
        $second = $this->push([$this->updateOf('categories', $category->id, ['name' => 'x', 'icon' => 'y'], ['name' => 'z', 'icon' => 'i-base'])])->json('results.0');

        foreach ([$first, $second] as $result) {
            $this->assertSame('conflict', $result['status'], 'all or nothing: the protection that cannot be honoured is not half applied');
            $this->assertArrayNotHasKey('conflicts', $result);
        }
        $this->assertSame('i-base', $category->fresh()->icon);
        Log::shouldHaveReceived('warning')->once();

        // The same for a merge_columns key that is not a pushable column.
        config(['sync.push.tables.categories.groups' => [], 'sync.push.tables.categories.merge_columns' => ['slug' => 'strict']]);
        $this->app->forgetInstance(PushTables::class);
        $this->app->forgetInstance(PushService::class);
        [$other, $again] = $this->edited('unsound-2');
        $other->forceFill(['name' => 'sync-test-unsound-2-theirs'])->save();
        $this->assertSame('conflict', $this->push([$again])->json('results.0.status'));
    }

    public function test_the_groups_the_device_knows_are_the_groups_of_the_server(): void
    {
        $source = (string) file_get_contents(base_path('../web/src/app/core/offline/outbox-model.ts'));
        $this->assertSame(1, preg_match('/OUTBOX_GROUPS[^=]*=\s*(\{.*?\});/s', $source, $found));
        $json = preg_replace(['/(\w+):/', "/'/", '/,\s*([\]}])/'], ['"$1":', '"', '$1'], $found[1]);
        $device = json_decode((string) $json, true);
        $this->assertIsArray($device, 'OUTBOX_GROUPS of outbox-model.ts is no longer readable by this test');

        foreach ((array) config('sync.push.tables') as $table => $setting) {
            $this->assertSame(
                array_values((array) ($setting['groups'] ?? [])),
                array_values($device[$table] ?? []),
                "OUTBOX_GROUPS['{$table}'] (apps/web outbox-model.ts) must equal sync.push.tables.{$table}.groups",
            );
        }
    }

    public function test_a_text_column_is_compared_as_the_exact_string(): void
    {
        $this->actingAsUser();

        // "True" on the server, the device saw "True" and wants "true": a real change, written.
        $category = $this->category('text-case');
        $category->forceFill(['icon' => 'True'])->save();
        $written = $this->push([$this->updateOf('categories', $category->id, ['icon' => 'true'], ['icon' => 'True'])])->json('results.0');
        $this->assertSame('applied', $written['status']);
        $this->assertArrayNotHasKey('noop', $written);
        $this->assertSame('true', $category->fresh()->icon);

        // "1.0" on the server, a base of "1" the device never saw: not a match.
        $other = $this->category('text-number');
        $other->forceFill(['icon' => '1.0'])->save();
        $stale = $this->push([$this->updateOf('categories', $other->id, ['icon' => 'z'], ['icon' => '1'])])->json('results.0');
        $this->assertSame('conflict', $stale['status']);
        $this->assertSame('1.0', $other->fresh()->icon);

        // A merge keeps the difference too: "TRUE" is not "true", so it is a conflict, not "unchanged".
        $third = $this->category('text-merge');
        $third->forceFill(['icon' => 'TRUE', 'order' => 5])->save();
        $merged = $this->push([$this->updateOf('categories', $third->id, ['icon' => 'true', 'order' => 6], ['icon' => 'x', 'order' => 5])])->json('results.0');
        $this->assertSame('merged', $merged['status']);
        $this->assertSame(['order'], $merged['applied']);
        $this->assertSame([], $merged['unchanged']);
        $this->assertSame('TRUE', $merged['conflicts']['icon']['server']);

        // A numeric column keeps the by-value comparison.
        $numeric = $this->category('number');
        $numeric->forceFill(['order' => 5])->save();
        $same = $this->push([$this->updateOf('categories', $numeric->id, ['order' => 6], ['order' => '5.0'])])->json('results.0');
        $this->assertSame('applied', $same['status']);
    }
}
