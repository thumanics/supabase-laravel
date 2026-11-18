<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Step 6, end to end on a product-like table (`offline_notes`: a per-user Row
 * Level Security policy `auth.uid() = owner_id`, a hidden column): user A's device
 * holds a row, the row is reassigned to B, A's next synchronisation tells A that
 * something may have left (and nothing else), and the device's own check through
 * the Data API removes the row.
 */
class SyncRowScopedSweepTest extends SyncTestCase
{
    /** The check the device runs (see `SyncService.sweep`): which of MY keys does the Data API still show me. */
    private function stillVisible(string $keys): array
    {
        return array_map('strval', array_column(
            $this->withHeaders(['Prefer' => 'count=exact, read=primary'])->getJson('/rest/v1/'.self::NOTES.'?select=id&id=in.('.$keys.')')->assertOk()->json(),
            'id',
        ));
    }

    public function test_a_row_reassigned_to_another_user_leaves_the_first_device_and_teaches_it_nothing_else(): void
    {
        $a = $this->actingAsUser('user');
        $b = $this->makeUser('user');
        DB::table(self::NOTES)->insert([
            ['id' => 1, 'owner_id' => $a->id, 'title' => 'stays', 'secret' => 's1'],
            ['id' => 2, 'owner_id' => $a->id, 'title' => 'handed over', 'secret' => 's2'],
        ]);

        // A's device copies what it sees.
        $held = [];
        $cursor = $this->drain(self::NOTES, null, $held);
        $this->assertEqualsCanonicalizing(['1', '2'], array_map('strval', array_column($held[self::NOTES], 'id')));

        // The row is reassigned to B.
        DB::table(self::NOTES)->where('id', 2)->update(['owner_id' => $b->id, 'title' => 'B private title']);

        $response = $this->pull(self::NOTES, $cursor)->assertOk();
        $part = $response->json('tables.'.self::NOTES);
        $this->assertSame([], $part['upserts'], 'nothing visible changed');
        $this->assertTrue($part['sweep'], 'something may have left: check what you hold');
        $this->assertArrayNotHasKey('removed', $part);
        $this->assertArrayNotHasKey('deleted', $part);
        $raw = (string) $response->getContent();
        $this->assertStringNotContainsString('B private title', $raw);
        $this->assertStringNotContainsString((string) $b->id.'"', $raw);

        // The device's check: row 2 is no longer in the answer, row 1 is.
        $this->assertSame(['1'], $this->stillVisible('1,2'));

        // B's device receives the row.
        Sanctum::actingAs($b);
        $mine = $this->pull(self::NOTES)->assertOk()->json('tables.'.self::NOTES.'.upserts');
        $this->assertSame(['B private title'], array_column($mine, 'title'));
    }

    public function test_a_row_that_leaves_without_any_journal_entry_is_found_by_the_periodic_check(): void
    {
        $a = $this->actingAsUser('user');
        $b = $this->makeUser('user');
        DB::table(self::NOTES)->insert([
            ['id' => 11, 'owner_id' => $a->id, 'title' => 'kept'],
            ['id' => 12, 'owner_id' => $a->id, 'title' => 'moved by a rule that does not journal'],
        ]);
        $cursor = $this->drain(self::NOTES, null);

        // A change that never reached the journal (a policy that depends on another table, or on time).
        DB::table(self::NOTES)->where('id', 12)->update(['owner_id' => $b->id]);
        DB::table('sync_changes')->where('table_name', self::NOTES)->delete();

        $part = $this->pull(self::NOTES, $cursor)->assertOk()->json('tables.'.self::NOTES);
        $this->assertFalse($part['sweep'], 'the pull cannot know');
        $this->assertSame([], $part['upserts']);

        $this->assertSame(['11'], $this->stillVisible('11,12'), 'the periodic check does');
    }

    public function test_a_check_for_keys_the_user_never_saw_reveals_nothing(): void
    {
        $a = $this->actingAsUser('user');
        $b = $this->makeUser('user');
        DB::table(self::NOTES)->insert([
            ['id' => 21, 'owner_id' => $a->id, 'title' => 'mine'],
            ['id' => 22, 'owner_id' => $b->id, 'title' => 'theirs'],
        ]);

        // A row of B's and a key that does not exist look the same to A.
        $this->assertSame(['21'], $this->stillVisible('21,22,9999'));
    }
}
