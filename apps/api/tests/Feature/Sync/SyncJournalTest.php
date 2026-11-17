<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use SupabaseLaravel\Sync\Journal\ChangeJournal;
use SupabaseLaravel\Sync\Journal\Epoch;
use SupabaseLaravel\Sync\Schema\JournalSchema;

/**
 * The journal: one row per insert, update or delete of a synchronised
 * table, written by the trigger in the writer's own transaction.
 */
class SyncJournalTest extends SyncTestCase
{
    public function test_insert_update_and_delete_are_journaled_with_the_key_as_text(): void
    {
        $category = $this->category('journal');
        $id = (string) $category->getKey();

        $category->update(['name' => 'sync-test-journal-2']);
        $category->delete();

        $entries = $this->journal('categories');
        $this->assertSame(['I', 'U', 'D'], array_map(fn (object $entry): string => $entry->op, $entries));
        $this->assertSame([$id, $id, $id], array_map(fn (object $entry): string => $entry->row_key, $entries));
        $this->assertTrue(collect($entries)->every(fn (object $entry): bool => (int) $entry->xid > 0));
    }

    public function test_a_rolled_back_write_leaves_nothing(): void
    {
        DB::beginTransaction();
        $this->category('rolled-back');
        $this->assertCount(1, $this->journal('categories'), 'visible to the writer itself');
        DB::rollBack();

        $this->assertSame([], $this->journal('categories'));
    }

    public function test_changing_the_key_is_a_delete_of_the_old_key_and_an_update_of_the_new_one(): void
    {
        DB::table(self::NOTES)->insert(['id' => 10, 'owner_id' => 1, 'title' => 'a']);
        DB::table(self::NOTES)->where('id', 10)->update(['id' => 11]);

        $entries = array_map(fn (object $entry): string => $entry->op.$entry->row_key, $this->journal(self::NOTES));
        $this->assertSame(['I10', 'D10', 'U11'], $entries);
    }

    public function test_truncate_is_one_entry_that_tells_clients_to_start_again(): void
    {
        $this->actingAsUser();
        DB::table(self::NOTES)->insert(['id' => 1, 'owner_id' => 1, 'title' => 'a']);
        $cursor = $this->drain(self::NOTES, null);

        DB::statement('truncate table '.self::NOTES);

        $this->assertSame('T', $this->journal(self::NOTES)[1]->op);
        $this->pull(self::NOTES, $cursor)->assertOk()->assertJson(['resync' => true, 'reason' => 'truncated']);
    }

    public function test_the_install_command_is_idempotent_and_removes_triggers(): void
    {
        $schema = app(JournalSchema::class);

        $this->artisan('sync:install')->assertSuccessful();
        $this->artisan('sync:install')->assertSuccessful();
        $installed = $schema->installed();
        $this->assertSame('id', $installed['categories']);
        $this->assertSame('id', $installed[self::NOTES]);
        $this->assertCount(
            1,
            DB::select("select 1 from pg_trigger where tgname = 'sync_capture' and tgrelid = 'categories'::regclass"),
        );

        $this->artisan('sync:install', ['tables' => ['categories'], '--remove' => true])->assertSuccessful();
        $this->assertArrayNotHasKey('categories', $schema->installed());
        $this->category('untracked');
        $this->assertSame([], $this->journal('categories'));

        $this->artisan('sync:install', ['tables' => ['categories']])->assertSuccessful();
        $this->assertArrayHasKey('categories', $schema->installed());
    }

    public function test_a_table_with_secrets_is_refused(): void
    {
        config(['sync.tables' => [...config('sync.tables'), 'personal_access_tokens']]);

        $this->artisan('sync:install', ['tables' => ['personal_access_tokens']])->assertFailed();

        $this->assertArrayNotHasKey('personal_access_tokens', app(JournalSchema::class)->installed());
    }

    public function test_a_table_without_a_single_column_key_is_refused(): void
    {
        $schema = app(JournalSchema::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exactly one column');
        $schema->install('model_has_roles');
    }

    public function test_prune_removes_old_entries_and_remembers_how_far(): void
    {
        $this->category('old');
        $this->category('new');
        $old = $this->journal('categories')[0];
        DB::table('sync_changes')->where('seq', $old->seq)->update(['created_at' => now()->subDays(40)]);

        $this->artisan('sync:prune')->assertSuccessful();

        $this->assertCount(1, $this->journal('categories'));
        $mark = app(ChangeJournal::class)->prunedThrough();
        $this->assertSame([(int) $old->xid, (int) $old->seq], $mark);
    }

    public function test_the_epoch_is_stable_and_changes_when_rotated_or_after_a_restore(): void
    {
        $epoch = app(Epoch::class);
        $first = $epoch->current();
        $this->assertSame($first, $epoch->current());

        Artisan::call('sync:epoch', ['--rotate' => true]);
        $afterRotate = $epoch->current();
        $this->assertNotSame($first, $afterRotate);

        // The database companion writes the row of a completed restore after the restore.
        $id = (string) Str::uuid();
        DB::table('database_restore_requests')->insert(['id' => $id, 'target' => now(), 'status' => 'completed']);
        try {
            $this->assertNotSame($afterRotate, $epoch->current());
        } finally {
            DB::table('database_restore_requests')->where('id', $id)->delete();
        }
        $this->assertSame($afterRotate, $epoch->current());
    }
}
