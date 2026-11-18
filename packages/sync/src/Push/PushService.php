<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Push;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\ErrorTranslator;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Http\Preferences;
use SupabaseLaravel\Rest\Http\TablePipeline;
use SupabaseLaravel\Rest\Operations\Reader;
use SupabaseLaravel\Rest\Operations\Writer;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Orion\OrionRequestFactory;
use SupabaseLaravel\Rest\Query\Condition;
use SupabaseLaravel\Rest\Query\LogicGroup;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Query\SelectField;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Rest\Support\Representation;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Sync\Pull\TableReader;
use SupabaseLaravel\Sync\Schema\JournalSchema;
use SupabaseLaravel\Sync\Support\SyncTables;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Applies the mutations of `POST /sync/v1/push`, one after the other, each
 * through the Data API's own write path and in a savepoint of its own.
 *
 * ## How one mutation is isolated from the next
 *
 * The request already runs in the transaction of the `rls` middleware. Each
 * mutation goes through TablePipeline, which opens a nested transaction (a
 * SAVEPOINT) on the model's connection around everything the mutation does:
 * the row lock, the comparison, Writer::update (Form Request, policy, hooks,
 * Orion's own nested transaction) and the ledger entry. A refusal (validation,
 * policy, a constraint) throws out of that savepoint, which is rolled back,
 * and is turned into the `rejected` answer of THAT mutation; the transaction
 * of the request, and the mutations applied before, are untouched. (Writer
 * alone rolls a whole batch back; this is what the Data API's PATCH does for
 * its single statement, applied per mutation.)
 *
 * What stops the whole batch instead (nothing of it is kept, the client sends
 * it again with the same ids): an unexpected server error (5xx).
 *
 * ## The answer to one mutation
 *
 *  - applied   the row as the server now has it (`row`); `noop` when the
 *              server already held the wanted values;
 *  - duplicate this id was handled before: `outcome` is what was answered
 *              then (for `applied`, with the row as it is now); nothing is
 *              applied twice;
 *  - conflict  a changed column no longer holds the `base` value and is not
 *              the wanted value either: NOTHING is written, `server` holds the
 *              current values of the changed columns, `columns` the ones in
 *              conflict;
 *  - rejected  validation, authorization, read-only table, unknown or
 *              non-writable column: the Data API's own `error`;
 *  - gone      the row does not exist or the caller cannot see it (the two
 *              are one answer on purpose).
 */
class PushService
{
    public function __construct(
        private readonly RlsManager $rls,
        private readonly JournalSchema $schema,
        private readonly SyncTables $syncTables,
        private readonly PushTables $pushTables,
        private readonly MutationLedger $ledger,
        private readonly ResourceRegistry $registry,
        private readonly TablePipeline $pipeline,
        private readonly Reader $reader,
        private readonly Writer $writer,
        private readonly Representation $representation,
        private readonly OrionRequestFactory $requests,
        private readonly ErrorTranslator $translator,
        private readonly TableReader $tableReader,
    ) {}

    /**
     * @param  string  $user  the account the device's outbox belongs to, as the client says
     * @param  list<Mutation>  $mutations
     * @return array{results: list<array<string, mixed>>}
     *
     * @throws RestException
     */
    public function push(Request $request, string $user, array $mutations): array
    {
        // Who is asking, read once, before anything is done for them: every
        // ledger entry and every answer below is for this caller.
        $identifier = $request->user()?->getAuthIdentifier();
        if (! is_int($identifier) && ! is_string($identifier)) {
            throw new RestException(401, 'PGRST302', 'Anonymous access is disabled', null, 'Sign in, then retry.');
        }
        $caller = (string) $identifier;

        // The cookie is shared by every tab of the browser: the batch says whose
        // outbox it is, and is applied for nobody else. Nothing is looked at,
        // applied or ledgered for a batch that is not the caller's own.
        if ($user !== $caller) {
            throw new RestException(409, 'SYNC040', 'These changes belong to another account.', null, 'Check the session, then send again as the account that made them.');
        }

        // A second line against a ledger that only grows: an account that filled
        // it waits for the retention (or for `sync:prune`) before sending more.
        $cap = max(1, (int) config('sync.push.max_ledger_rows_per_user', 50000));
        if ($this->ledger->count($caller) >= $cap) {
            throw new RestException(429, 'SYNC041', 'Too many handled changes are still remembered for this account.', null, 'Try again later.');
        }

        /** @var array<string, string> $installed */
        $installed = $this->rls->asService(fn (): array => $this->schema->installed());

        $results = [];
        foreach ($mutations as $mutation) {
            $results[] = ['id' => $mutation->id] + $this->handle($request, $caller, $installed, $mutation);
        }

        return ['results' => $results];
    }

    /**
     * @param  array<string, string>  $installed
     * @return array<string, mixed>
     */
    private function handle(Request $request, string $caller, array $installed, Mutation $mutation): array
    {
        $known = $this->ledger->find($mutation->id);
        if ($known !== null) {
            return $this->replay($request, $caller, $installed, $mutation, $known);
        }

        // The allow-list first, before anything is built for the table.
        try {
            $this->syncTables->resolve([$mutation->table], $installed);
            if (! $this->pushTables->accepts($mutation->table)) {
                throw new RestException(403, 'SYNC020', "The table '{$mutation->table}' is read-only for synchronisation.", null, 'Only some tables accept changes made offline.');
            }
        } catch (RestException $exception) {
            // Decided from the mutation alone: a replay gets the same answer, no ledger entry.
            return $this->rejected($exception);
        }

        $definition = $this->registry->find($mutation->table) ?? throw RestException::tableNotFound($mutation->table);
        $base = $this->mutationRequest($request);
        $outcome = null;

        $response = $this->pipeline->run($base, $definition, function (OrionGateway $gateway) use ($base, $caller, $mutation, &$outcome): Response {
            $outcome = $this->apply($base, $gateway, $caller, $mutation);

            return new JsonResponse(null, 200);
        });

        $exception = property_exists($response, 'exception') ? $response->exception : null;
        if ($exception instanceof MutationRaced) {
            $raced = $this->ledger->find($mutation->id);

            return $raced === null
                ? $this->abort()
                : $this->replay($request, $caller, $installed, $mutation, $raced);
        }

        $error = match (true) {
            $exception instanceof Throwable => $this->translator->fromThrowable($exception, true),
            $response->getStatusCode() >= 400 => $this->translator->fromResponse($response),
            default => null,
        };
        if ($error === null && $outcome === null) {
            // A hook of the table answered in place of the update.
            $error = new RestException(500, 'SYNC004', 'A hook of the table answered instead of the update.');
        }
        if ($error instanceof PushRefusal) {
            return $this->rejected($error);
        }
        if ($error !== null) {
            // Not a verdict on this mutation: the batch is not kept, it is sent again.
            if ($error->status >= 500) {
                $this->abort();
            }
            $outcome = $this->rejected($error);
        }

        /** @var array<string, mixed> $outcome */
        if (! empty($outcome['deterministic'])) {
            unset($outcome['deterministic']);

            return $outcome;
        }

        return $this->settle($request, $caller, $installed, $mutation, $outcome);
    }

    /**
     * Inside the mutation's savepoint, under the caller's role and claims.
     *
     * @return array<string, mixed>
     */
    private function apply(Request $request, OrionGateway $gateway, string $caller, Mutation $mutation): array
    {
        $model = $gateway->model();
        $table = $mutation->table;

        // Names first: nothing is looked up for a column that may not change.
        $writable = $this->pushTables->writable($table, $model);
        foreach (array_keys($mutation->changes) as $column) {
            if (! in_array($column, $writable, true)) {
                throw new PushRefusal(403, '42501', "permission denied to update column {$table}.{$column}", null, 'This column cannot be changed by a synchronised mutation.');
            }
        }
        foreach (array_keys($mutation->base) as $column) {
            if (! array_key_exists($column, $mutation->changes)) {
                throw new PushRefusal(400, 'SYNC022', "The base names a column that is not changed: {$column}.");
            }
        }
        foreach (array_keys($mutation->changes) as $column) {
            if (! $this->pushTables->lastWriteWins($table, $column) && ! array_key_exists($column, $mutation->base)) {
                throw new PushRefusal(400, 'SYNC022', "The base value of the column {$column} is missing.", null, 'Send the value the device had when it edited.');
            }
        }

        $primaryKey = $model->getKeyName();
        if ($model->getKeyType() === 'int' && preg_match('/^\d{1,18}$/', $mutation->key) !== 1) {
            return ['status' => 'gone', 'deterministic' => true];
        }

        $query = new RestQuery(
            select: [new SelectField('*')],
            filters: new LogicGroup('and', [new Condition($primaryKey, 'eq', $mutation->key)]),
        );

        // What the caller may see (Orion's `view`, Row Level Security): a row
        // out of that is not there for them.
        if ($this->reader->targets($request, $gateway, $query)->isEmpty()) {
            return ['status' => 'gone'];
        }

        // The row is held from here to the end of the transaction: the
        // comparison below is made against the value nobody else can change.
        $current = $model->newQuery()->whereKey($mutation->key)->lockForUpdate()->first();
        if ($current === null) {
            return ['status' => 'gone'];
        }

        // The update authorization of the REST layer (the policy Writer::update
        // applies), BEFORE anything is compared or answered: a caller who may
        // view a row but not change it learns nothing from a base check.
        $gateway->authorize('update', $current);

        // A request that handled this very id while this one waited for the lock.
        if ($this->ledger->find($mutation->id) !== null) {
            throw new MutationRaced;
        }

        $serialization = $this->requests->forSerialization($request);
        $resource = $gateway->resourceClass();
        $server = $this->representation->rows([$current], [new SelectField('*')], $resource, $serialization)[0] ?? [];

        $wanted = [];
        $conflicts = [];
        foreach ($mutation->changes as $column => $value) {
            // Only what the API resource shows the caller is compared or reported.
            $exposed = array_key_exists($column, $server);
            $held = $exposed ? $server[$column] : null;
            if ($exposed && Values::same($held, $value)) {
                continue;
            }
            if (! $this->pushTables->lastWriteWins($table, $column) && (! $exposed || ! Values::same($held, $mutation->base[$column] ?? null))) {
                $conflicts[] = $column;

                continue;
            }
            $wanted[$column] = $value;
        }

        if ($conflicts !== []) {
            $values = [];
            foreach (array_keys($mutation->changes) as $column) {
                if (array_key_exists($column, $server)) {
                    $values[$column] = $server[$column];
                }
            }

            return ['status' => 'conflict', 'columns' => $conflicts, 'server' => $values];
        }

        $outcome = ['status' => 'applied'];
        if ($wanted === []) {
            // The server already holds what the device wants.
            $outcome['noop'] = true;
            // A no-op still has to be a value the Form Request accepts.
            $this->requests->make($request, $gateway, 'update', 'PATCH', $mutation->changes, $current->getAttribute($gateway->keyName()));
            $row = $server;
        } else {
            $entities = $this->writer->update($request, $gateway, $query, $wanted, new Preferences(['return' => 'representation', 'max-affected' => '1']));
            $entity = $entities->first();
            if ($entity === null) {
                return ['status' => 'gone'];
            }
            $row = $this->representation->rows([$entity], [new SelectField('*')], $resource, $serialization)[0] ?? [];
        }

        // In the savepoint of the update: both stay, or both go.
        if (! $this->ledger->record($mutation->id, $caller, $table, $mutation->key, $outcome)) {
            throw new MutationRaced;
        }

        return $outcome + ['row' => $row];
    }

    /**
     * An outcome that wrote nothing is recorded now (an applied one was
     * recorded with its update) and becomes the answer.
     *
     * @param  array<string, string>  $installed
     * @param  array<string, mixed>  $outcome
     * @return array<string, mixed>
     */
    private function settle(Request $request, string $caller, array $installed, Mutation $mutation, array $outcome): array
    {
        if (($outcome['status'] ?? null) !== 'applied' && ! $this->ledger->record($mutation->id, $caller, $mutation->table, $mutation->key, $outcome)) {
            $raced = $this->ledger->find($mutation->id);
            if ($raced !== null) {
                return $this->replay($request, $caller, $installed, $mutation, $raced);
            }
        }

        return $outcome;
    }

    /**
     * @param  array<string, string>  $installed
     * @param  array{user: string, table: string, key: string, outcome: array<string, mixed>}  $known
     * @return array<string, mixed>
     */
    private function replay(Request $request, string $caller, array $installed, Mutation $mutation, array $known): array
    {
        // An id of somebody else, or one reused for another row: the same
        // refusal, which says nothing about the other entry.
        if ($known['user'] !== $caller || $known['table'] !== $mutation->table || $known['key'] !== $mutation->key) {
            return $this->rejected(new RestException(409, 'SYNC010', 'This mutation id cannot be used.', null, 'Use a new id for every mutation.'));
        }

        $outcome = $known['outcome'];
        unset($outcome['row']);
        if (($outcome['status'] ?? null) === 'applied') {
            $outcome['row'] = $this->currentRow($request, $installed, $mutation);
        }

        return ['status' => 'duplicate', 'outcome' => $outcome];
    }

    /**
     * The row as the caller sees it now, null when they do not see it.
     *
     * @param  array<string, string>  $installed
     * @return array<string, mixed>|null
     */
    private function currentRow(Request $request, array $installed, Mutation $mutation): ?array
    {
        $keyColumn = $installed[$mutation->table] ?? null;
        if ($keyColumn === null || ! $this->pushTables->accepts($mutation->table)) {
            return null;
        }

        try {
            return $this->tableReader->byKeys($request, $mutation->table, $keyColumn, [$mutation->key])[$mutation->key] ?? null;
        } catch (RestException) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function rejected(RestException $error): array
    {
        return ['status' => 'rejected', 'error' => $error->toArray()];
    }

    /**
     * @throws RestException
     */
    private function abort(): never
    {
        throw new RestException(503, 'SYNC090', 'The changes could not be applied now.', null, 'Send the same batch again.');
    }

    /**
     * The caller's request as a PATCH of the primary, with nothing of the
     * push's own body or query string.
     */
    private function mutationRequest(Request $base): Request
    {
        $request = $base->duplicate([], []);
        $request->setMethod('PATCH');
        $request->server->set('REQUEST_METHOD', 'PATCH');
        $request->server->set('QUERY_STRING', '');
        $request->setJson($request->request);

        $request->headers->remove('Range');
        $request->headers->set('Prefer', 'return=representation');

        return $request;
    }
}
