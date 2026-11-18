<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Push;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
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
use SupabaseLaravel\Sync\Reserve\IdBlocks;
use SupabaseLaravel\Sync\Schema\JournalSchema;
use SupabaseLaravel\Sync\Source\Sources;
use SupabaseLaravel\Sync\Source\SyncSource;
use SupabaseLaravel\Sync\Support\PipelineRequest;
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
 *  - merged    (tables with `merge: fields`) some columns were written
 *              (`applied`), others were changed on both sides and were not
 *              (`conflicts`: column => mine / server / exposed); `row` is the
 *              row as the server now has it. When nothing could be written the
 *              answer is a `conflict` that carries the same `conflicts`;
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
        private readonly IdBlocks $blocks,
        private readonly Sources $sources,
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

        // Strictly in the order sent: a row created, edited, then deleted offline
        // is applied in that order. An insert that did not apply leaves its key
        // here, so that what follows on that key is told why (a dependency
        // failure), not that the row is "gone".
        $results = [];
        $failedInserts = [];
        foreach ($mutations as $mutation) {
            $result = ['id' => $mutation->id] + $this->handle($request, $caller, $installed, $mutation, $failedInserts);
            $results[] = $result;

            if ($mutation->kind === Mutation::INSERT && $this->failed($result)) {
                $failedInserts[$mutation->table."\0".$mutation->key] = $mutation->id;
            }
        }

        return ['results' => $results];
    }

    /**
     * Whether an answer is an insert that did not create the row.
     *
     * @param  array<string, mixed>  $result
     */
    private function failed(array $result): bool
    {
        $status = $result['status'] ?? null;
        if ($status === 'duplicate') {
            $outcome = $result['outcome'] ?? null;
            $status = is_array($outcome) ? ($outcome['status'] ?? null) : null;
        }

        return in_array($status, ['rejected', 'conflict'], true);
    }

    /**
     * @param  array<string, string>  $installed
     * @param  array<string, string>  $failedInserts  `table\0key` => id of the insert of this batch that did not apply
     * @return array<string, mixed>
     */
    private function handle(Request $request, string $caller, array $installed, Mutation $mutation, array $failedInserts): array
    {
        // Too large or malformed (decided from the mutation alone, see PushPayload): refused alone, not ledgered.
        if ($mutation->refusal !== null) {
            return $this->rejected($mutation->refusal);
        }

        $known = $this->ledger->find($mutation->id);
        if ($known !== null) {
            return $this->replay($request, $caller, $installed, $mutation, $known);
        }

        // A row whose creation was not accepted is not there to be edited or
        // deleted: said as such (the device undoes the whole chain), decided
        // from this batch alone, so not ledgered.
        $dependency = $failedInserts[$mutation->table."\0".$mutation->key] ?? null;
        if ($dependency !== null && $mutation->kind !== Mutation::INSERT) {
            return $this->rejected(new RestException(409, 'SYNC070', 'This change depends on a creation that was not accepted.', $dependency, 'The row was never created: undo the changes made to it.'));
        }

        // The allow-list first, before anything is built for the table.
        try {
            $this->syncTables->resolve([$mutation->table], $installed);
            if (! $this->pushTables->accepts($mutation->table)) {
                throw new RestException(403, 'SYNC020', "The table '{$mutation->table}' is read-only for synchronisation.", null, 'Only some tables accept changes made offline.');
            }
            if (! $this->pushTables->allows($mutation->table, $mutation->kind)) {
                throw new RestException(403, 'SYNC021', "The table '{$mutation->table}' does not accept this kind of change ({$mutation->kind}).", null, 'Only some tables accept creations and deletions made offline.');
            }
        } catch (RestException $exception) {
            // Decided from the mutation alone: a replay gets the same answer, no ledger entry.
            return $this->rejected($exception);
        }

        $source = $this->sources->for($mutation->table);
        if ($source !== null) {
            return $this->handleSource($request, $caller, $installed, $mutation, $source);
        }

        $definition = $this->registry->find($mutation->table) ?? throw RestException::tableNotFound($mutation->table);
        $base = $this->mutationRequest($request, $mutation->kind);
        $outcome = null;

        $response = $this->pipeline->run($base, $definition, function (OrionGateway $gateway) use ($base, $caller, $mutation, &$outcome): Response {
            $outcome = match ($mutation->kind) {
                Mutation::INSERT => $this->applyInsert($base, $gateway, $caller, $mutation),
                Mutation::DELETE => $this->applyDelete($base, $gateway, $caller, $mutation),
                default => $this->apply($base, $gateway, $caller, $mutation),
            };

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
            if ($error->errorCode === 'SYNC053' && $mutation->kind === Mutation::INSERT && ctype_digit($mutation->key)) {
                // The savepoint undid the spend of the id: spend it again, outside it, so that it is never offered again.
                $this->blocks->spend($caller, $mutation->table, (int) $mutation->key);
            }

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
     * A mutation of a table the application serves itself (see SyncSource):
     * the same savepoint, the same ledger and the same answers as a table of the
     * Data API; only the judgement is the source's.
     *
     * @param  array<string, string>  $installed
     * @return array<string, mixed>
     */
    private function handleSource(Request $request, string $caller, array $installed, Mutation $mutation, SyncSource $source): array
    {
        $base = $this->mutationRequest($request, $mutation->kind);
        $outcome = null;
        $error = null;

        try {
            $outcome = $this->rls->connection()->transaction(
                fn (): array => $source->apply($base, $caller, $mutation, $this->ledger, $this->blocks),
            );
        } catch (MutationRaced) {
            $raced = $this->ledger->find($mutation->id);

            return $raced === null ? $this->abort() : $this->replay($request, $caller, $installed, $mutation, $raced);
        } catch (Throwable $exception) {
            $error = $this->translator->fromThrowable($exception, true);
        }

        if ($error instanceof PushRefusal) {
            return $this->rejected($error);
        }
        if ($error !== null) {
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

        $this->pushTables->audit($table, $writable);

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
        $unchanged = [];
        foreach ($mutation->changes as $column => $value) {
            // Only what the API resource shows the caller is compared or reported.
            $exposed = array_key_exists($column, $server);
            $held = $exposed ? $server[$column] : null;
            $kind = $this->pushTables->kind($model, $column);
            if ($exposed && Values::same($held, $value, $kind)) {
                $unchanged[] = $column;

                continue;
            }
            if (! $this->pushTables->lastWriteWins($table, $column) && (! $exposed || ! Values::same($held, $mutation->base[$column] ?? null, $kind))) {
                $conflicts[] = $column;

                continue;
            }
            $wanted[$column] = $value;
        }

        // A group changes as a whole: one member in conflict takes the others of
        // the mutation with it, and none of them is written.
        foreach ($this->pushTables->groups($table) as $group) {
            $members = array_values(array_intersect($group, array_keys($mutation->changes)));
            if (array_intersect($members, $conflicts) === []) {
                continue;
            }
            foreach ($members as $member) {
                if (! in_array($member, $conflicts, true)) {
                    $conflicts[] = $member;
                }
                unset($wanted[$member]);
                $unchanged = array_values(array_diff($unchanged, [$member]));
            }
        }
        $conflicts = array_values(array_intersect(array_keys($mutation->changes), $conflicts));

        $detail = null;
        if ($conflicts !== []) {
            $values = [];
            foreach (array_keys($mutation->changes) as $column) {
                if (array_key_exists($column, $server)) {
                    $values[$column] = $server[$column];
                }
            }

            $strict = array_filter($conflicts, fn (string $column): bool => $this->pushTables->mergeMode($table, $column) === 'strict') !== [];
            if ($strict) {
                // All or nothing: the default, and any column declared strict.
                return ['status' => 'conflict', 'columns' => $conflicts, 'server' => $values];
            }

            $detail = $this->conflictDetail($conflicts, $mutation->changes, $server);
            if ($wanted === []) {
                return ['status' => 'conflict', 'columns' => $conflicts, 'server' => $values, 'conflicts' => $detail];
            }
        }

        $outcome = ['status' => 'applied'];
        if ($wanted === []) {
            // The server already holds what the device wants.
            $outcome['noop'] = true;
            // A no-op still has to be a value the Form Request accepts.
            $this->requests->make($request, $gateway, 'update', 'PATCH', $mutation->changes, $current->getAttribute($gateway->keyName()));
            $row = $server;
        } else {
            // Only what is written goes through the Form Request: a partial update
            // the validation did not see is never applied.
            $entities = $this->writer->update($request, $gateway, $query, $wanted, new Preferences(['return' => 'representation', 'max-affected' => '1']));
            $entity = $entities->first();
            if ($entity === null) {
                return ['status' => 'gone'];
            }
            $row = $this->representation->rows([$entity], [new SelectField('*')], $resource, $serialization)[0] ?? [];
        }

        if ($detail !== null) {
            // The ledger keeps the verdict: which columns were written, which were not. Never a value.
            $stored = ['status' => 'merged', 'applied' => array_keys($wanted), 'conflict_columns' => $conflicts];
            if (! $this->ledger->record($mutation->id, $caller, $table, $mutation->key, $stored, Mutation::UPDATE)) {
                throw new MutationRaced;
            }

            return ['status' => 'merged', 'applied' => array_keys($wanted), 'unchanged' => $unchanged, 'conflicts' => $detail, 'row' => $row];
        }

        // In the savepoint of the update: both stay, or both go.
        if (! $this->ledger->record($mutation->id, $caller, $table, $mutation->key, $outcome, Mutation::UPDATE)) {
            throw new MutationRaced;
        }

        return $outcome + ['row' => $row];
    }

    /**
     * What each conflicting column holds on both sides: the device's value and
     * the server's, the latter only when the API resource shows the column to
     * the caller NOW (`exposed`), and only for a row they can see.
     *
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $changes  the device's wanted values
     * @param  array<string, mixed>|null  $server  the row as the caller sees it, null when they do not
     * @return array<string, array{mine: mixed, server: mixed, exposed: bool}>
     */
    private function conflictDetail(array $columns, array $changes, ?array $server): array
    {
        // Never below what one mutation may change: a column left out of the detail would be
        // in none of applied / unchanged / conflicts, and the device could not tell what became of it.
        $cap = max(1, (int) config('sync.push.max_conflicts', 30), (int) config('sync.push.max_changes', 30));
        $detail = [];
        foreach (array_slice($columns, 0, $cap) as $column) {
            if (! array_key_exists($column, $changes)) {
                continue;
            }
            $exposed = $server !== null && array_key_exists($column, $server);
            $detail[$column] = ['mine' => $changes[$column], 'server' => $exposed ? $server[$column] : null, 'exposed' => $exposed];
        }

        return $detail;
    }

    /**
     * A row created offline, inside the mutation's savepoint, under the
     * caller's role and claims.
     *
     * The key is the device's: a reserved integer (spent here, once, by the
     * account that holds the block) or a UUID it generated. It is never taken
     * from the values: the Form Request, the policy, the hooks and the fill
     * rules are those of `POST /rest/v1/{table}`, and the key is set just
     * before the INSERT (Writer::insertWithKey). An existing row with that key
     * is an error, never an overwrite.
     *
     * @return array<string, mixed>
     */
    private function applyInsert(Request $request, OrionGateway $gateway, string $caller, Mutation $mutation): array
    {
        $model = $gateway->model();
        $table = $mutation->table;

        // Names first: nothing is looked up for a column that may not be set.
        $writable = $this->pushTables->writable($table, $model);
        foreach (array_keys($mutation->values) as $column) {
            if (! in_array($column, $writable, true)) {
                throw new PushRefusal(403, '42501', "permission denied to insert column {$table}.{$column}", null, 'This column cannot be set by a synchronised creation.');
            }
        }

        $reserved = $this->reservesKeys($model);
        $key = $this->insertKey($model, $mutation->key, $reserved);

        // May this caller create rows of the table at all? Asked before the
        // reservation or the key is looked at.
        $gateway->authorize('create', $model::class);

        // A request that handled this very id while this one was running.
        if ($this->ledger->find($mutation->id) !== null) {
            throw new MutationRaced;
        }

        if ($reserved && ! $this->blocks->spend($caller, $table, (int) $key)) {
            // One answer for an id that was never reserved, is somebody else's,
            // expired or was already spent: nothing says which.
            throw new RestException(409, 'SYNC050', 'This identifier was not reserved for this account, or was already used.', null, 'Reserve identifiers again, then create the row with a new one.');
        }

        $entity = $this->writer->insertWithKey($request, $gateway, $mutation->values, $key);
        if ($entity === null) {
            // A hook of the table answered in place of the insert.
            throw new PushRefusal(409, 'SYNC004', 'A hook of the table answered instead of the creation.');
        }
        if ((string) $entity->getKey() !== $mutation->key) {
            // Never expected (another listener took the announced key, model events muted):
            // this mutation only is refused, what was written goes with the savepoint.
            throw new PushRefusal(409, 'SYNC053', 'The row could not be created with the announced key.', null, 'Reserve identifiers again, then create the row with a new one.');
        }

        $row = $this->representation->rows([$entity], [new SelectField('*')], $gateway->resourceClass(), $this->requests->forSerialization($request))[0] ?? [];

        $outcome = ['status' => 'applied'];
        // In the savepoint of the insert (and of the spent id): all stay, or all go.
        if (! $this->ledger->record($mutation->id, $caller, $table, $mutation->key, $outcome, Mutation::INSERT)) {
            throw new MutationRaced;
        }

        return $outcome + ['row' => $row];
    }

    /**
     * A row deleted offline, inside the mutation's savepoint, under the
     * caller's role and claims.
     *
     * What the caller cannot see does not exist for them (`gone`, one answer).
     * What they see they may be refused to delete (`rejected`), and that is
     * decided BEFORE `base` is compared with the row, so a caller who may not
     * delete learns nothing from a conflict. When `base` is sent and the row
     * differs on any column it names, nothing is deleted (`conflict`, with
     * the row as the caller sees it). The delete itself is the Data API's
     * (soft or hard, as the model does).
     *
     * @return array<string, mixed>
     */
    private function applyDelete(Request $request, OrionGateway $gateway, string $caller, Mutation $mutation): array
    {
        $model = $gateway->model();
        $table = $mutation->table;

        $primaryKey = $model->getKeyName();
        if (! $this->wellFormedKey($model, $mutation->key)) {
            return ['status' => 'gone', 'deterministic' => true];
        }

        $query = new RestQuery(
            select: [new SelectField('*')],
            filters: new LogicGroup('and', [new Condition($primaryKey, 'eq', $mutation->key)]),
        );

        // What the caller may see (Orion's `view`, Row Level Security): a row
        // out of that is not there for them.
        if ($this->reader->targets($request, $gateway, $query)->isEmpty()) {
            return $this->alreadyDeleted($request, $gateway, $caller, $mutation);
        }

        $current = $model->newQuery()->whereKey($mutation->key)->lockForUpdate()->first();
        if ($current === null) {
            return ['status' => 'gone'];
        }

        // The delete authorization of the REST layer, BEFORE anything is
        // compared or answered.
        $gateway->authorize('delete', $current);

        if ($this->ledger->find($mutation->id) !== null) {
            throw new MutationRaced;
        }

        $serialization = $this->requests->forSerialization($request);
        $resource = $gateway->resourceClass();
        $server = $this->representation->rows([$current], [new SelectField('*')], $resource, $serialization)[0] ?? [];

        $conflicts = $this->changedColumns($model, $current, $server, $mutation->base);
        if ($conflicts !== []) {
            return ['status' => 'conflict', 'columns' => $conflicts, 'server' => $server];
        }

        $this->writer->delete($request, $gateway, $query, new Preferences(['return' => 'representation', 'max-affected' => '1']), []);

        $outcome = ['status' => 'applied'];
        if (! $this->ledger->record($mutation->id, $caller, $table, $mutation->key, $outcome, Mutation::DELETE)) {
            throw new MutationRaced;
        }

        return $outcome;
    }

    /**
     * The columns of a delete's `base` that differ from the row now.
     *
     * The base is a snapshot of the row AS THE API RESOURCE SHOWED IT to the
     * device, so it is compared with the current row in that same
     * representation, key by key. Only REAL table columns are compared (not
     * hidden, not the server-maintained timestamps): a key the Resource
     * computes (a translated label, a derived value) or one the current
     * representation lacks protects nothing and is ignored, never an error. A
     * real column also counts as unchanged when the stored value (not its
     * Resource spelling) equals the base, so a representation that depends on
     * the request language cannot turn a delete into a conflict. A real edit
     * by someone else changes a real column and still conflicts.
     *
     * @param  array<string, mixed>  $server  the row as the Resource shows it now
     * @param  array<string, scalar|null>  $base
     * @return list<string>
     */
    private function changedColumns(Model $model, Model $current, array $server, array $base): array
    {
        $columns = $this->pushTables->known($model);
        $volatile = [$model->getCreatedAtColumn(), $model->getUpdatedAtColumn(), 'deleted_at'];

        $changed = [];
        foreach ($base as $column => $value) {
            if (! in_array($column, $columns, true) || in_array($column, $volatile, true) || ! array_key_exists($column, $server)) {
                continue;
            }
            $kind = $this->pushTables->kind($model, $column);
            if (! Values::same($server[$column], $value, $kind) && ! Values::same($current->getAttribute($column), $value, $kind)) {
                $changed[] = $column;
            }
        }

        return $changed;
    }

    /**
     * No row the caller may see: a row that does not exist, that they cannot
     * see, and one that was never theirs are one answer (`gone`) ... except a
     * row of a soft-deleting table that is already in the trash and that the
     * caller may see and delete: deleting it again is `applied` (nothing to
     * do), so that a replay by another device is quiet.
     *
     * @return array<string, mixed>
     */
    private function alreadyDeleted(Request $request, OrionGateway $gateway, string $caller, Mutation $mutation): array
    {
        $model = $gateway->model();
        if (! in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
            return ['status' => 'gone'];
        }

        $trashed = $model->newQuery()->withoutGlobalScope(SoftDeletingScope::class)->whereKey($mutation->key)->first();
        if (! $trashed instanceof Model || ! method_exists($trashed, 'trashed') || ! $trashed->trashed()) {
            return ['status' => 'gone'];
        }
        if (! $gateway->allows('show', $trashed) || ! $gateway->allows('delete', $trashed)) {
            return ['status' => 'gone'];
        }
        if ($this->ledger->find($mutation->id) !== null) {
            throw new MutationRaced;
        }

        $outcome = ['status' => 'applied', 'noop' => true];
        if (! $this->ledger->record($mutation->id, $caller, $mutation->table, $mutation->key, $outcome, Mutation::DELETE)) {
            throw new MutationRaced;
        }

        return $outcome;
    }

    /**
     * Whether the table's keys are handed out by the server (an integer
     * sequence, reserved in blocks) rather than made on the device (UUID).
     */
    private function reservesKeys(Model $model): bool
    {
        return $model->getKeyType() === 'int' && $model->getIncrementing();
    }

    /**
     * The key of an insert, checked for its form BEFORE anything is looked up:
     * a reserved integer, or a canonical UUID v4 / v7 (lower case) made on the
     * device. Anything else is refused, never coerced.
     *
     * @throws PushRefusal
     */
    private function insertKey(Model $model, string $key, bool $reserved): int|string
    {
        if ($reserved) {
            if (preg_match('/^[1-9]\d{0,17}$/', $key) !== 1) {
                throw new PushRefusal(400, 'SYNC051', 'The key of a created row must be one of the identifiers reserved for the account.', null, 'Reserve identifiers, then use one of them.');
            }

            return (int) $key;
        }

        if ($model->getIncrementing() || $model->getKeyType() !== 'string' || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[47][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $key) !== 1) {
            throw new PushRefusal(400, 'SYNC051', 'The key of a created row must be a UUID (version 4 or 7) made on the device.', null, 'Generate a canonical lower-case UUID.');
        }

        return $key;
    }

    /**
     * Whether `$key` has the shape of a key of this table at all (an integer,
     * or a canonical UUID of any version); one that has not can match nothing.
     */
    private function wellFormedKey(Model $model, string $key): bool
    {
        if ($model->getKeyType() === 'int') {
            return preg_match('/^\d{1,18}$/', $key) === 1;
        }

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $key) === 1;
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
        // The ledger keeps the verdict, never row data: what a conflict showed of the
        // server's row is read again, as the caller may see it THEN, on a replay.
        $stored = $outcome;
        unset($stored['server'], $stored['conflicts']);
        if (isset($outcome['conflicts'])) {
            $stored['detail'] = true;
        }
        if (! in_array($outcome['status'] ?? null, ['applied', 'merged'], true) && ! $this->ledger->record($mutation->id, $caller, $mutation->table, $mutation->key, $stored, $mutation->kind)) {
            $raced = $this->ledger->find($mutation->id);
            if ($raced !== null) {
                return $this->replay($request, $caller, $installed, $mutation, $raced);
            }
        }

        return $outcome;
    }

    /**
     * @param  array<string, string>  $installed
     * @param  array{user: string, table: string, key: string, kind: string, outcome: array<string, mixed>}  $known
     * @return array<string, mixed>
     */
    private function replay(Request $request, string $caller, array $installed, Mutation $mutation, array $known): array
    {
        // An id of somebody else, or one reused for another row: the same
        // refusal, which says nothing about the other entry.
        if ($known['user'] !== $caller || $known['table'] !== $mutation->table || $known['key'] !== $mutation->key || $known['kind'] !== $mutation->kind) {
            return $this->rejected(new RestException(409, 'SYNC010', 'This mutation id cannot be used.', null, 'Use a new id for every mutation.'));
        }

        $outcome = $known['outcome'];
        unset($outcome['row']);
        $status = $outcome['status'] ?? null;
        if (in_array($status, ['applied', 'merged'], true) && $mutation->kind !== Mutation::DELETE) {
            $outcome['row'] = $this->currentRow($request, $installed, $mutation);
        }
        if ($status === 'merged') {
            // Nothing is applied again: what was written stays, the values of what
            // was not are read again, as the caller may see them now.
            $columns = array_values(array_map('strval', (array) ($outcome['conflict_columns'] ?? [])));
            unset($outcome['conflict_columns']);
            $outcome['conflicts'] = $this->conflictDetail($columns, $mutation->changes, $outcome['row'] ?? null);
        }
        if ($status === 'conflict') {
            // null: the row is no longer visible to the caller.
            $row = $this->currentRow($request, $installed, $mutation);
            $outcome['server'] = match (true) {
                $row === null => null,
                $mutation->kind === Mutation::DELETE => $row,
                default => array_intersect_key($row, $mutation->changes),
            };
            if (! empty($outcome['detail']) && $mutation->kind !== Mutation::DELETE) {
                $outcome['conflicts'] = $this->conflictDetail(array_values(array_map('strval', (array) ($outcome['columns'] ?? []))), $mutation->changes, $row);
            }
        }
        unset($outcome['detail']);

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
     * The caller's request as the Data API request of the mutation's kind
     * (PATCH, POST, DELETE), with nothing of the push's own body or query
     * string.
     */
    private function mutationRequest(Request $base, string $kind): Request
    {
        return PipelineRequest::as($base, match ($kind) {
            Mutation::INSERT => 'POST',
            Mutation::DELETE => 'DELETE',
            default => 'PATCH',
        });
    }
}
