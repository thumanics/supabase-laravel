<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Helpers of the tests of the offline creations, deletions and reservations
 * (step 4).
 */
abstract class OfflineWriteTestCase extends SyncTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Small blocks are rounded up in production; the tests ask for the exact count they need.
        config(['sync.reserve.min_block' => 1]);
    }

    /**
     * @param  list<array<string, mixed>>  $mutations
     */
    protected function push(array $mutations): TestResponse
    {
        return $this->postJson('/sync/v1/push', ['user' => (string) app('auth')->guard('sanctum')->id(), 'mutations' => $mutations]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected function insertOf(string $table, int|string $key, array $values, ?string $id = null): array
    {
        return ['id' => $id ?? (string) Str::uuid(), 'kind' => 'insert', 'table' => $table, 'key' => $key, 'values' => $values];
    }

    /**
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    protected function deleteOf(string $table, int|string $key, array $base = [], ?string $id = null): array
    {
        $mutation = ['id' => $id ?? (string) Str::uuid(), 'kind' => 'delete', 'table' => $table, 'key' => $key];
        if ($base !== []) {
            $mutation['base'] = $base;
        }

        return $mutation;
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    protected function updateOf(string $table, int|string $key, array $changes, array $base = [], ?string $id = null): array
    {
        return ['id' => $id ?? (string) Str::uuid(), 'table' => $table, 'key' => $key, 'changes' => $changes, 'base' => $base];
    }

    protected function reserve(string $table = 'categories', int $count = 5): TestResponse
    {
        return $this->postJson('/sync/v1/reserve', ['table' => $table, 'count' => $count]);
    }

    /**
     * Reserves `$count` ids of `categories` and returns them.
     *
     * @return list<int>
     */
    protected function reserved(int $count = 5, string $table = 'categories'): array
    {
        /** @var list<int> $ids */
        $ids = $this->reserve($table, $count)->assertOk()->json('ids');

        return $ids;
    }

    /** The next value the sequence of a table would hand out is not read (that would burn it): this is its last one. */
    protected function lastSequenceValue(string $table = 'categories'): int
    {
        return (int) DB::scalar('select last_value from '.$table.'_id_seq');
    }
}
