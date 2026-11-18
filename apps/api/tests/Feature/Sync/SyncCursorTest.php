<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Sync\Journal\Epoch;
use SupabaseLaravel\Sync\Support\Cursor;

/**
 * What a caller can and cannot learn from the journal: signed cursors, no
 * key of a row the caller does not see on a row-scoped table, the listing
 * authorization on every page, and the index the journal is read through.
 */
class SyncCursorTest extends SyncTestCase
{
    public function test_a_row_scoped_table_names_no_key_it_does_not_return_and_asks_for_a_sweep(): void
    {
        $user = $this->actingAsUser('user');
        $other = $this->makeUser('user');
        DB::table(self::NOTES)->insert([
            ['id' => 101, 'owner_id' => $user->id, 'title' => 'mine', 'secret' => 's'],
            ['id' => 102, 'owner_id' => $other->id, 'title' => 'theirs', 'secret' => 's'],
        ]);
        $cursor = $this->drain(self::NOTES, null);

        // Reassigned to the other user, another of the other user's rows changes, one is created and deleted.
        DB::table(self::NOTES)->where('id', 101)->update(['owner_id' => $other->id, 'title' => 'now theirs']);
        DB::table(self::NOTES)->where('id', 102)->update(['title' => 'theirs, edited']);
        DB::table(self::NOTES)->insert(['id' => 103, 'owner_id' => $other->id, 'title' => 'gone soon']);
        DB::table(self::NOTES)->where('id', 103)->delete();

        $response = $this->pull(self::NOTES, $cursor)->assertOk();
        $part = $response->json('tables.'.self::NOTES);

        $this->assertSame(['primary_key', 'visibility', 'upserts', 'sweep'], array_keys($part));
        $this->assertSame([], $part['upserts']);
        $this->assertTrue($part['sweep']);
        $encoded = (string) json_encode($response->json());
        foreach (['101', '102', '103', 'theirs'] as $leak) {
            $this->assertStringNotContainsString($leak, $encoded);
        }
    }

    public function test_a_forged_low_cursor_learns_no_key_of_a_row_scoped_table(): void
    {
        $user = $this->actingAsUser('user');
        $other = $this->makeUser('user');
        DB::table(self::NOTES)->insert([
            ['id' => 201, 'owner_id' => $user->id, 'title' => 'mine'],
            ['id' => 202, 'owner_id' => $other->id, 'title' => 'theirs'],
        ]);
        DB::table(self::NOTES)->where('id', 202)->update(['title' => 'edited']);
        DB::table(self::NOTES)->where('id', 202)->delete();

        $response = $this->pull(self::NOTES, $this->forge(self::NOTES, 0, 0, $user))->assertOk();
        $part = $response->json('tables.'.self::NOTES);

        $this->assertSame(['primary_key', 'visibility', 'upserts', 'sweep'], array_keys($part));
        $this->assertSame([201], array_column($part['upserts'], 'id'));
        $this->assertTrue($part['sweep']);
        $this->assertStringNotContainsString('"id":202', (string) json_encode($response->json()));
    }

    public function test_a_shared_table_still_names_deleted_and_removed_keys(): void
    {
        $this->actingAsUser();
        $category = $this->category('shared');
        $cursor = $this->drain('categories', null);
        $category->delete();

        $part = $this->pull('categories', $cursor)->assertOk()->json('tables.categories');

        $this->assertSame([(string) $category->id], $part['deleted']);
        $this->assertSame([], $part['removed']);
        $this->assertArrayNotHasKey('sweep', $part);
    }

    public function test_a_page_of_deletes_only_still_runs_the_listing_authorization(): void
    {
        DB::table(self::LOCKED)->insert(['id' => 7, 'title' => 'x']);
        DB::table(self::LOCKED)->where('id', 7)->delete();
        $member = $this->actingAsUser('user');

        $this->assertSame(403, $this->getJson('/rest/v1/'.self::LOCKED)->status(), 'the Data API refuses the listing');

        // A cursor of its own, from before the delete: the page holds a tombstone only.
        $response = $this->pull(self::LOCKED, $this->forge(self::LOCKED, 0, 0, $member));

        $response->assertStatus(403);
        $this->assertStringNotContainsString('"7"', (string) $response->getContent());
        $this->pull(self::LOCKED)->assertStatus(403);
    }

    public function test_a_forged_unsigned_tampered_or_borrowed_cursor_is_answered_with_a_resync(): void
    {
        $user = $this->actingAsUser('user');
        $other = $this->makeUser('user');
        $genuine = $this->drain(self::NOTES, null);

        // A well-formed payload nobody signed.
        $payload = $this->base64(['v' => 1, 'e' => app(Epoch::class)->current(), 't' => Cursor::hashOf([self::NOTES]), 'x' => 0, 's' => 0]);
        $this->pull(self::NOTES, $payload)->assertOk()->assertJson(['resync' => true, 'reason' => 'invalid_cursor', 'next_cursor' => null]);
        $this->pull(self::NOTES, $payload.'.AAAA')->assertOk()->assertJson(['resync' => true]);
        $this->pull(self::NOTES, 'not-a-cursor')->assertOk()->assertJson(['resync' => true]);

        // A signed cursor with a byte of the signature changed, and a signature under another payload.
        [, $signature] = explode('.', $genuine);
        $this->pull(self::NOTES, explode('.', $genuine)[0].'.'.($signature[0] === 'A' ? 'B' : 'A').substr($signature, 1))->assertOk()->assertJson(['resync' => true]);
        $this->pull(self::NOTES, $this->base64(['v' => 1, 'e' => 'x', 't' => 'y', 'x' => 0, 's' => 0]).'.'.$signature)->assertOk()->assertJson(['resync' => true]);

        // Signed, but for a position that cannot exist.
        $this->pull(self::NOTES, $this->forge(self::NOTES, -5, 0, $user))->assertOk()->assertJson(['resync' => true]);
        $this->pull(self::NOTES, $this->forge(self::NOTES, 0, PHP_INT_MAX, $user))->assertOk()->assertJson(['resync' => true]);

        // The cursor of another account is useless to this one.
        $this->pull(self::NOTES, $this->forge(self::NOTES, 0, 0, $other))->assertOk()->assertJson(['resync' => true]);

        // The genuine one still works, request after request.
        $this->pull(self::NOTES, $genuine)->assertOk()->assertJson(['resync' => false]);
        $again = $this->pull(self::NOTES, $genuine)->assertOk();
        $this->assertFalse($again->json('resync'));
        $this->pull(self::NOTES, $again->json('next_cursor'))->assertOk()->assertJson(['resync' => false]);
    }

    public function test_the_journal_is_read_through_the_index_by_table(): void
    {
        $this->category('indexed');

        $plan = DB::transaction(function (): string {
            DB::statement('set local enable_seqscan = off');
            DB::statement('set local enable_bitmapscan = off');

            return collect(DB::select(
                "explain select seq, xid::text, table_name, row_key, op from public.sync_changes where table_name in ('categories') and (xid, seq) > (cast('0' as xid8), 0) and xid < cast('99999999' as xid8) order by xid, seq limit 10",
            ))->pluck('QUERY PLAN')->implode("\n");
        });

        $this->assertStringContainsString('sync_changes_table_cursor_index', $plan);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function base64(array $payload): string
    {
        return rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');
    }
}
