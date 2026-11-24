<?php

namespace Tests\Feature\Storage;

use Illuminate\Support\Facades\DB;

/**
 * `supabase-storage.max_total_bytes`: a ceiling for every object together
 * (set per project by the platform in a multi-project installation).
 */
class StorageQuotaTest extends StorageTestCase
{
    public function test_without_a_ceiling_nothing_is_refused(): void
    {
        $this->openBucket('docs');
        $this->assertNull(config('supabase-storage.max_total_bytes'));

        $this->actAs($this->owner);
        $this->rawUpload('docs', 'a.txt', str_repeat('a', 500), 'text/plain')->assertOk();
    }

    public function test_an_upload_over_the_total_ceiling_is_refused_and_leaves_no_file(): void
    {
        config(['supabase-storage.max_total_bytes' => 100]);
        $this->openBucket('docs');

        $this->actAs($this->owner);
        $this->rawUpload('docs', 'a.txt', str_repeat('a', 60), 'text/plain')->assertOk();
        $files = count($this->disk()->allFiles());

        // 60 stored + 60 > 100, whoever uploads: the total counts the objects of everybody.
        $this->actAs($this->other);
        $this->rawUpload('docs', 'b.txt', str_repeat('b', 60), 'text/plain')
            ->assertStatus(413)
            ->assertJsonPath('error', 'quota_exceeded');

        $this->assertDatabaseMissing('storage_objects', ['name' => 'b.txt']);
        $this->assertCount($files, $this->disk()->allFiles(), 'the refused file is not left on the disk');

        $this->rawUpload('docs', 'c.txt', str_repeat('c', 40), 'text/plain')->assertOk();
    }

    public function test_the_total_is_read_under_a_lock_inside_the_transaction_of_the_write(): void
    {
        $this->openBucket('docs');
        $this->actAs($this->owner);

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $position = static function (string $needle) use (&$queries): ?int {
            foreach ($queries as $index => $sql) {
                if (str_contains($sql, $needle)) {
                    return $index;
                }
            }

            return null;
        };

        // No ceiling: no lock, no total.
        $this->rawUpload('docs', 'a.txt', str_repeat('a', 60), 'text/plain')->assertOk();
        $this->assertNull($position('pg_advisory_xact_lock'));

        config(['supabase-storage.max_total_bytes' => 100]);
        $queries = [];
        $level = null;
        DB::listen(static function ($query) use (&$level): void {
            if (str_contains($query->sql, 'pg_advisory_xact_lock')) {
                $level = $query->connection->transactionLevel();
            }
        });
        $outside = DB::connection()->transactionLevel();

        $this->rawUpload('docs', 'b.txt', str_repeat('b', 30), 'text/plain')->assertOk();

        $lock = $position('pg_advisory_xact_lock');
        $total = $position("metadata->>'size'");
        $inserts = array_keys(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'insert into "storage_objects"')));
        $insert = $inserts === [] ? null : end($inserts);
        $this->assertNotNull($lock);
        $this->assertNotNull($total);
        $this->assertNotNull($insert);
        $this->assertGreaterThan($outside, $level, 'the lock is taken inside the transaction of the write');
        $this->assertLessThan($total, $lock, 'locked, then counted');
        $this->assertLessThan($insert, $total, 'counted, then written, in the same transaction');

        $this->rawUpload('docs', 'c.txt', str_repeat('c', 30), 'text/plain')->assertStatus(413);
    }
}
