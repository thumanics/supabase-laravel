<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Reserve;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\ErrorTranslator;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Http\TablePipeline;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Sync\Push\Mutation;
use SupabaseLaravel\Sync\Push\PushTables;
use SupabaseLaravel\Sync\Schema\JournalSchema;
use SupabaseLaravel\Sync\Source\Sources;
use SupabaseLaravel\Sync\Source\SyncSource;
use SupabaseLaravel\Sync\Support\PipelineRequest;
use SupabaseLaravel\Sync\Support\SyncTables;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * `POST /sync/v1/reserve`: hands the signed-in account a block of primary
 * keys of a table with an integer sequence key, to create rows offline.
 *
 * ## Why an id of a block can never collide with an online insert
 *
 * Every id comes from the table's own sequence through nextval(), which gives
 * a value to exactly one caller, once, whatever happens to the transaction
 * that asked (nextval is not rolled back). The sequence has moved past the
 * block when the block is handed over, so an online insert, which takes its
 * id from the same sequence, can only receive a larger value. The ids of a
 * block need not be consecutive (an online insert may take the value between
 * two of ours): that is why the block stores the list, not a range.
 *
 * ## What happens to an id that is never used
 *
 * It is burnt: after `expires_at` the block is refused, then removed by
 * `sync:prune`; the sequence never goes back, so the value is never handed to
 * anybody again. A gap in the numbering is the whole cost.
 *
 * ## What the ids reveal, and how it is limited
 *
 * A block shows where the table's sequence stood, that is, roughly how many
 * rows were ever created in it, including rows the caller cannot see. The
 * answer is limited to accounts that may CREATE rows in the table (the
 * table's own `create` policy is asked first), and the caps bound how often
 * and how far the sequence can be read or advanced: at most `max_block` ids
 * per request, `max_outstanding` unspent ids and `max_per_day` ids a day for
 * an account and a table, a few requests a minute. For the accounts allowed
 * to create them, the size of such tables (reference data) is not a secret.
 *
 * A block belongs to the account whose session asked: no endpoint lists the
 * blocks, and an insert spends an id only for the account that holds it.
 */
class ReservationService
{
    public function __construct(
        private readonly RlsManager $rls,
        private readonly JournalSchema $schema,
        private readonly SyncTables $syncTables,
        private readonly PushTables $pushTables,
        private readonly ResourceRegistry $registry,
        private readonly TablePipeline $pipeline,
        private readonly ErrorTranslator $translator,
        private readonly IdBlocks $blocks,
        private readonly Sources $sources,
    ) {}

    /**
     * @return array{user: string, table: string, ids: list<int>, expires_at: string}
     *
     * @throws RestException
     */
    public function reserve(Request $request, string $table, int $count): array
    {
        $identifier = $request->user()?->getAuthIdentifier();
        if (! is_int($identifier) && ! is_string($identifier)) {
            throw new RestException(401, 'PGRST302', 'Anonymous access is disabled', null, 'Sign in, then retry.');
        }
        $caller = (string) $identifier;

        $maxBlock = max(1, (int) config('sync.reserve.max_block', 100));
        if ($count < 1) {
            throw RestException::invalidBody('count must be a positive integer.');
        }
        if ($count > $maxBlock) {
            throw new RestException(413, 'SYNC034', 'The block is too large.', "At most {$maxBlock} ids per request.");
        }
        // Small requests are rounded up: a block is a row to scan, ids are cheap.
        $count = max($count, min($maxBlock, max(1, (int) config('sync.reserve.min_block', 10))));

        /** @var array<string, string> $installed */
        $installed = $this->rls->asService(fn (): array => $this->schema->installed());

        // The allow-list first: nothing is built for a table that is not offered.
        $this->syncTables->resolve([$table], $installed);
        if (! $this->pushTables->accepts($table) || ! $this->pushTables->allows($table, Mutation::INSERT)) {
            throw new RestException(403, 'SYNC021', "The table '{$table}' does not accept rows created offline.", null, 'Only some tables accept creations made offline.');
        }
        $keyColumn = $installed[$table];

        $source = $this->sources->for($table);
        if ($source !== null) {
            return $this->reserveFromSource($request, $source, $caller, $table, $keyColumn, $count);
        }

        $definition = $this->registry->find($table) ?? throw RestException::tableNotFound($table);
        $result = null;

        $response = $this->pipeline->run(PipelineRequest::as($request, 'POST'), $definition, function (OrionGateway $gateway) use ($caller, $table, $keyColumn, $count, &$result): Response {
            $model = $gateway->model();

            // Who may create rows of the table is decided by its own policy,
            // before anything about the table's sequence is read or moved.
            $gateway->authorize('create', $model::class);

            if ($model->getKeyType() !== 'int' || ! $model->getIncrementing() || $model->getKeyName() !== $keyColumn) {
                throw new RestException(422, 'SYNC061', "The table '{$table}' has no integer key to reserve.", null, 'Create the key on the device (a UUID) instead.');
            }

            $this->blocks->lock($caller, $table);

            $maxBlocks = max(1, (int) config('sync.reserve.max_blocks', 20));
            if ($this->blocks->liveBlocks($caller, $table) >= $maxBlocks) {
                throw new RestException(429, 'SYNC060', 'Too many reserved identifiers are still unused.', null, 'Use the ones already reserved, or wait for them to expire.');
            }

            $maxOutstanding = max(1, (int) config('sync.reserve.max_outstanding', 500));
            if ($this->blocks->outstanding($caller, $table) + $count > $maxOutstanding) {
                throw new RestException(429, 'SYNC060', 'Too many reserved identifiers are still unused.', null, 'Use the ones already reserved, or wait for them to expire.');
            }
            $maxPerDay = max(1, (int) config('sync.reserve.max_per_day', 1000));
            if ($this->blocks->reservedSince($caller, $table, 24) + $count > $maxPerDay) {
                throw new RestException(429, 'SYNC062', 'Too many identifiers were reserved today.', null, 'Try again tomorrow.');
            }

            $ids = $this->blocks->draw($table, $keyColumn, $count);
            if (count($ids) !== $count) {
                throw new RestException(422, 'SYNC061', "The table '{$table}' has no sequence to reserve from.", null, 'Create the key on the device (a UUID) instead.');
            }

            $ttl = max(1, (int) config('sync.reserve.ttl_days', 60));
            $expires = $this->blocks->store($caller, $table, $ids, $ttl);
            $result = ['user' => $caller, 'table' => $table, 'ids' => $ids, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expires)];

            return new JsonResponse(null, 200);
        });

        $exception = property_exists($response, 'exception') ? $response->exception : null;
        if ($exception instanceof Throwable) {
            throw $this->translator->fromThrowable($exception, true);
        }
        if ($response->getStatusCode() >= 400) {
            throw $this->translator->fromResponse($response);
        }
        if ($result === null) {
            throw new RestException(500, 'SYNC004', 'A hook of the table answered instead of the reservation.');
        }

        return $result;
    }

    /**
     * The same block, for a table the application serves itself: who may create
     * rows is the source's decision (asked before the sequence is touched), the
     * caps and the draw are the package's.
     *
     * @return array{user: string, table: string, ids: list<int>, expires_at: string}
     */
    private function reserveFromSource(Request $request, SyncSource $source, string $caller, string $table, string $keyColumn, int $count): array
    {
        $this->rls->connection()->transaction(function () use ($request, $source, $caller, $table, $keyColumn, $count, &$result): void {
            $source->assertMayCreate($request);

            if ($source->keyColumn() !== $keyColumn) {
                throw new RestException(500, 'SYNC003', 'The primary key of the source is not the one the journal records.');
            }

            $this->blocks->lock($caller, $table);

            if ($this->blocks->liveBlocks($caller, $table) >= max(1, (int) config('sync.reserve.max_blocks', 20))
                || $this->blocks->outstanding($caller, $table) + $count > max(1, (int) config('sync.reserve.max_outstanding', 500))) {
                throw new RestException(429, 'SYNC060', 'Too many reserved identifiers are still unused.', null, 'Use the ones already reserved, or wait for them to expire.');
            }
            if ($this->blocks->reservedSince($caller, $table, 24) + $count > max(1, (int) config('sync.reserve.max_per_day', 1000))) {
                throw new RestException(429, 'SYNC062', 'Too many identifiers were reserved today.', null, 'Try again tomorrow.');
            }

            $ids = $this->blocks->draw($table, $keyColumn, $count);
            if (count($ids) !== $count) {
                throw new RestException(422, 'SYNC061', "The table '{$table}' has no sequence to reserve from.", null, 'Create the key on the device (a UUID) instead.');
            }

            $expires = $this->blocks->store($caller, $table, $ids, max(1, (int) config('sync.reserve.ttl_days', 60)));
            $result = ['user' => $caller, 'table' => $table, 'ids' => $ids, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expires)];
        });

        /** @var array{user: string, table: string, ids: list<int>, expires_at: string} $result */
        return $result;
    }
}
