<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Source;

use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Sync\Push\Mutation;
use SupabaseLaravel\Sync\Push\MutationLedger;
use SupabaseLaravel\Sync\Reserve\IdBlocks;

/**
 * A synchronised table that is NOT served by the Data API (no Orion resource):
 * the application reads and writes it through its own endpoints and rules (the
 * runtime modules' `module_records` is the one). The sync package keeps the
 * journal, the cursor, the ledger, the id blocks, the batch rules and the
 * answers; the source supplies only what the Data API supplied for the other
 * tables: who may list, the rows a caller may see (always as that caller, under
 * Row Level Security), and the judgement of a mutation.
 *
 * A source never widens what the application's own endpoints allow: it must
 * authorize and validate through the very same services.
 */
interface SyncSource
{
    /** The primary key column the journal records (a single integer or uuid column). */
    public function keyColumn(): string;

    /**
     * The listing authorization, before anything about the table is returned.
     *
     * @throws RestException
     */
    public function assertMayList(Request $request): void;

    /**
     * The rows with these keys the caller may see now, by key (as text).
     *
     * @param  list<string>  $keys
     * @return array<array-key, array<string, mixed>> row by key (an integer key is an int index in PHP)
     */
    public function byKeys(Request $request, array $keys): array;

    /**
     * One page by key: the rows after `$after`, at most `$limit`.
     *
     * @return array{rows: array<array-key, array<string, mixed>>, more: bool}
     */
    public function page(Request $request, ?string $after, int $limit): array;

    /**
     * May this caller be handed identifiers to create rows? Asked before the
     * sequence is touched.
     *
     * @throws RestException
     */
    public function assertMayCreate(Request $request): void;

    /**
     * Judges one mutation inside the savepoint the push opened for it, as the
     * caller, and returns the outcome PushService answers (`applied` with
     * `row`, `merged`, `conflict`, `gone`, ...). A refusal is thrown (PushRefusal,
     * RestException, a validation or authorization exception); an `applied` or
     * `merged` outcome is recorded in the ledger by the source, in the same
     * savepoint, and an insert spends its reserved id through `$blocks`.
     *
     * @return array<string, mixed>
     */
    public function apply(Request $request, string $caller, Mutation $mutation, MutationLedger $ledger, IdBlocks $blocks): array;

    /**
     * The row as the caller sees it now (null when they do not), for a replay.
     *
     * @return array<string, mixed>|null
     */
    public function currentRow(Request $request, string $key): ?array;
}
