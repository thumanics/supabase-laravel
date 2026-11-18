<?php

declare(strict_types=1);

namespace App\Sync;

use App\Models\Module;
use App\Models\ModuleRecord;
use App\Services\Modules\ModuleRecordAccess;
use App\Services\Modules\ModuleRecordValidator;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Sync\Push\Mutation;
use SupabaseLaravel\Sync\Push\MutationLedger;
use SupabaseLaravel\Sync\Push\MutationRaced;
use SupabaseLaravel\Sync\Push\PushRefusal;
use SupabaseLaravel\Sync\Push\Values;
use SupabaseLaravel\Sync\Reserve\IdBlocks;
use SupabaseLaravel\Sync\Source\SyncSource;

/**
 * The records of the runtime modules (`module_records`) as a synchronised
 * table: the journal, the signed cursor, the ledger, the id blocks, the batch
 * rules and the answers are the sync package's; what a caller may see and what
 * a mutation may do is the module engine's own.
 *
 * ## The shape of a row on the wire
 *
 * A record keeps its values in the `data` jsonb document, but the machinery of
 * the package (and of the device) works one COLUMN at a time. So a row travels
 * FLAT: `id`, `module_id`, `created_by`, `created_at`, `updated_at`, and one
 * column `data__<field key>` per field the module DECLARES NOW. A key the
 * schema no longer declares is never sent. A mutation names the same columns,
 * so the conflict check, the per-column merge and the manual resolution all
 * work on the keys of the document: two people editing different fields of one
 * record merge; the document is never compared or written as one blob.
 *
 * ## Same judge as the endpoints
 *
 * Visibility and actions: ModuleRecordAccess (enabled module, roles, managed
 * module, the action allowed by the module, the creator or an administrator for
 * a change or a delete), the same class the record controller uses. Validation:
 * ModuleRecordValidator over the WHOLE resulting document (what the server
 * holds with the written keys laid over it), the same class. Row Level
 * Security applies on top, since everything runs under the caller's role.
 *
 * What the caller cannot see is `gone` (a row of a module they cannot open, a
 * row that does not exist: one answer). A module that is gone, disabled or
 * closed to the caller answers one message to a creation.
 */
class ModuleRecordsSource implements SyncSource
{
    public const TABLE = 'module_records';

    public const PREFIX = 'data__';

    /** The longest column name a push accepts (PushPayload): a longer field key is not synchronised. */
    private const COLUMN_MAX = 63;

    /** Field types compared as exact text (a number typed as text stays text). */
    private const TEXTUAL = ['text', 'textarea', 'richtext', 'email', 'url', 'phone', 'select', 'file', 'date', 'datetime'];

    /** @var array<int, Module>|null managed modules open to the caller, by id */
    private ?array $modules = null;

    public function __construct(
        private readonly ModuleRecordValidator $validator,
        private readonly ModuleRecordAccess $access,
    ) {}

    public function keyColumn(): string
    {
        return 'id';
    }

    public function assertMayList(Request $request): void
    {
        $this->user($request);
    }

    public function assertMayCreate(Request $request): void
    {
        $user = $this->user($request);

        foreach ($this->openModules($request) as $module) {
            if ($this->access->denial($module, $user, 'create') === null) {
                return;
            }
        }

        throw new RestException(403, '42501', 'permission denied', null, 'No module lets this account create records.');
    }

    public function byKeys(Request $request, array $keys): array
    {
        $ids = array_values(array_filter($keys, static fn (string $key): bool => preg_match('/^\d{1,18}$/', $key) === 1));
        if ($ids === []) {
            return [];
        }

        $modules = $this->openModules($request);
        $found = [];
        foreach (array_chunk($ids, 500) as $part) {
            foreach (ModuleRecord::query()->whereIn('module_id', array_keys($modules))->whereIn('id', $part)->orderBy('id')->get() as $record) {
                $found[(string) $record->id] = $this->render($record, $modules[$record->module_id]);
            }
        }

        return $found;
    }

    public function page(Request $request, ?string $after, int $limit): array
    {
        $modules = $this->openModules($request);
        $size = max(1, min($limit, (int) config('modules.max_page_size', 100) * 10));

        $query = ModuleRecord::query()->whereIn('module_id', array_keys($modules))->orderBy('id')->limit($size + 1);
        if ($after !== null && preg_match('/^\d{1,18}$/', $after) === 1) {
            $query->where('id', '>', (int) $after);
        }

        $records = $query->get();
        $more = $records->count() > $size;

        $rows = [];
        foreach ($more ? $records->take($size) : $records as $record) {
            $rows[(string) $record->id] = $this->render($record, $modules[$record->module_id]);
        }

        return ['rows' => $rows, 'more' => $more];
    }

    public function currentRow(Request $request, string $key): ?array
    {
        return $this->byKeys($request, [$key])[$key] ?? null;
    }

    public function apply(Request $request, string $caller, Mutation $mutation, MutationLedger $ledger, IdBlocks $blocks): array
    {
        return match ($mutation->kind) {
            Mutation::INSERT => $this->insert($request, $caller, $mutation, $ledger, $blocks),
            Mutation::DELETE => $this->delete($request, $caller, $mutation, $ledger),
            default => $this->update($request, $caller, $mutation, $ledger),
        };
    }

    // ---------------------------------------------------------------------
    // update
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function update(Request $request, string $caller, Mutation $mutation, MutationLedger $ledger): array
    {
        // Names first: nothing is looked up for a column that is not a key of a document.
        $this->assertDataColumns(array_keys($mutation->changes), 'change');
        foreach (array_keys($mutation->base) as $column) {
            if (! array_key_exists($column, $mutation->changes)) {
                throw new PushRefusal(400, 'SYNC022', "The base names a column that is not changed: {$column}.");
            }
        }
        foreach (array_keys($mutation->changes) as $column) {
            if (! array_key_exists($column, $mutation->base)) {
                throw new PushRefusal(400, 'SYNC022', "The base value of the column {$column} is missing.", null, 'Send the value the device had when it edited.');
            }
        }

        if (preg_match('/^\d{1,18}$/', $mutation->key) !== 1) {
            return ['status' => 'gone', 'deterministic' => true];
        }

        $user = $this->user($request);
        $record = ModuleRecord::query()->whereKey((int) $mutation->key)->first();
        $module = $record === null ? null : Module::query()->find($record->module_id);
        if ($record === null || $module === null || $this->access->denial($module, $user) !== null) {
            return ['status' => 'gone'];
        }

        // The rules of the update endpoint, BEFORE anything is compared or answered.
        $this->authorize($user, $module, $record, 'edit');

        // Held from here to the end of the transaction: what follows is judged on a row nobody else can change.
        $record = ModuleRecord::query()->whereKey($record->id)->lockForUpdate()->first();
        if ($record === null) {
            return ['status' => 'gone'];
        }

        if ($ledger->find($mutation->id) !== null) {
            throw new MutationRaced;
        }

        $fields = $module->fieldMap();
        $this->assertDeclared($mutation->changes, $fields);

        $server = $this->render($record, $module);
        $wanted = [];
        $conflicts = [];
        $unchanged = [];
        foreach ($mutation->changes as $column => $value) {
            $field = $fields[$this->keyOf($column)];
            $held = $server[$column] ?? null;
            $kind = in_array($field['type'] ?? 'text', self::TEXTUAL, true) ? 'text' : 'other';
            if (Values::same($held, $value, $kind)) {
                $unchanged[] = $column;

                continue;
            }
            if (! Values::same($held, $mutation->base[$column] ?? null, $kind)) {
                $conflicts[] = $column;

                continue;
            }
            $wanted[$column] = $value;
        }

        $detail = null;
        if ($conflicts !== []) {
            $values = [];
            foreach (array_keys($mutation->changes) as $column) {
                $values[$column] = $server[$column] ?? null;
            }
            $detail = [];
            foreach ($conflicts as $column) {
                $detail[$column] = ['mine' => $mutation->changes[$column], 'server' => $server[$column] ?? null, 'exposed' => true];
            }
            if ($wanted === []) {
                return ['status' => 'conflict', 'columns' => $conflicts, 'server' => $values, 'conflicts' => $detail];
            }
        }

        if ($wanted !== []) {
            // Only what is written reaches the validator, laid over what the server holds: the same
            // validation as PATCH /api/modules/{slug}/records/{id}, on the whole resulting document.
            $record->setAttribute('data', $this->validator->validate($module, $this->payload($wanted), $record));
            $record->save();
            $server = $this->render($record->refresh(), $module);
        }

        if ($detail !== null) {
            $stored = ['status' => 'merged', 'applied' => array_keys($wanted), 'conflict_columns' => $conflicts];
            if (! $ledger->record($mutation->id, $caller, self::TABLE, $mutation->key, $stored, Mutation::UPDATE)) {
                throw new MutationRaced;
            }

            return ['status' => 'merged', 'applied' => array_keys($wanted), 'unchanged' => $unchanged, 'conflicts' => $detail, 'row' => $server];
        }

        $outcome = ['status' => 'applied'];
        if ($wanted === []) {
            $outcome['noop'] = true;
        }
        if (! $ledger->record($mutation->id, $caller, self::TABLE, $mutation->key, $outcome, Mutation::UPDATE)) {
            throw new MutationRaced;
        }

        return $outcome + ['row' => $server];
    }

    // ---------------------------------------------------------------------
    // insert
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function insert(Request $request, string $caller, Mutation $mutation, MutationLedger $ledger, IdBlocks $blocks): array
    {
        $this->assertDataColumns(array_keys($mutation->values), 'value');
        if (preg_match('/^[1-9]\d{0,17}$/', $mutation->key) !== 1) {
            throw new PushRefusal(400, 'SYNC051', 'The key of a created row must be one of the identifiers reserved for the account.', null, 'Reserve identifiers, then use one of them.');
        }
        if ($mutation->scope === null) {
            throw new PushRefusal(400, 'SYNC082', 'A record to create must say which module it belongs to.', null, 'Send the slug of the module as `scope`.');
        }

        $user = $this->user($request);
        $module = Module::query()->where('slug', $mutation->scope)->first();
        // One answer for a module that is gone, disabled, not managed or closed to the caller.
        if ($module === null || $this->access->denial($module, $user) !== null) {
            throw new RestException(409, 'SYNC080', 'This module is no longer available.', null, 'Refresh the modules; the record cannot be created.');
        }
        if (($denial = $this->access->denial($module, $user, 'create')) !== null) {
            throw new RestException(403, '42501', $denial['message']);
        }

        $this->assertDeclared($mutation->values, $module->fieldMap());

        if ($ledger->find($mutation->id) !== null) {
            throw new MutationRaced;
        }

        if (! $blocks->spend($caller, self::TABLE, (int) $mutation->key)) {
            throw new RestException(409, 'SYNC050', 'This identifier was not reserved for this account, or was already used.', null, 'Reserve identifiers again, then create the row with a new one.');
        }

        // The validation of POST /api/modules/{slug}/records.
        $document = $this->validator->validate($module, $this->payload($mutation->values));
        $record = new ModuleRecord(['module_id' => $module->id, 'data' => $document, 'created_by' => $user->getKey()]);
        $record->id = (int) $mutation->key;
        $record->save();

        if ((string) $record->getKey() !== $mutation->key) {
            throw new PushRefusal(409, 'SYNC053', 'The row could not be created with the announced key.', null, 'Reserve identifiers again, then create the row with a new one.');
        }

        $outcome = ['status' => 'applied'];
        if (! $ledger->record($mutation->id, $caller, self::TABLE, $mutation->key, $outcome, Mutation::INSERT)) {
            throw new MutationRaced;
        }

        return $outcome + ['row' => $this->render($record->refresh(), $module)];
    }

    // ---------------------------------------------------------------------
    // delete
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function delete(Request $request, string $caller, Mutation $mutation, MutationLedger $ledger): array
    {
        if (preg_match('/^\d{1,18}$/', $mutation->key) !== 1) {
            return ['status' => 'gone', 'deterministic' => true];
        }

        $user = $this->user($request);
        $record = ModuleRecord::query()->whereKey((int) $mutation->key)->first();
        if ($record === null) {
            return $this->alreadyDeleted($user, $caller, $mutation, $ledger);
        }
        $module = Module::query()->find($record->module_id);
        if ($module === null || $this->access->denial($module, $user) !== null) {
            return ['status' => 'gone'];
        }

        // The delete rules of the endpoint, BEFORE `base` is compared.
        $this->authorize($user, $module, $record, 'delete');

        $record = ModuleRecord::query()->whereKey($record->id)->lockForUpdate()->first();
        if ($record === null) {
            return ['status' => 'gone'];
        }

        if ($ledger->find($mutation->id) !== null) {
            throw new MutationRaced;
        }

        $server = $this->render($record, $module);
        $fields = $module->fieldMap();
        $conflicts = [];
        foreach ($mutation->base as $column => $value) {
            if (! str_starts_with($column, self::PREFIX) || ! isset($fields[$this->keyOf($column)])) {
                continue;
            }
            $kind = in_array($fields[$this->keyOf($column)]['type'] ?? 'text', self::TEXTUAL, true) ? 'text' : 'other';
            if (! Values::same($server[$column] ?? null, $value, $kind)) {
                $conflicts[] = $column;
            }
        }
        if ($conflicts !== []) {
            return ['status' => 'conflict', 'columns' => $conflicts, 'server' => $server];
        }

        $record->delete();

        $outcome = ['status' => 'applied'];
        if (! $ledger->record($mutation->id, $caller, self::TABLE, $mutation->key, $outcome, Mutation::DELETE)) {
            throw new MutationRaced;
        }

        return $outcome;
    }

    /**
     * No live row the caller can see. A row that does not exist, that they cannot see and one that
     * was never theirs are one answer (`gone`), except a record already in the trash that they may
     * see and delete: deleting it again is `applied` (nothing to do).
     *
     * @return array<string, mixed>
     */
    private function alreadyDeleted(mixed $user, string $caller, Mutation $mutation, MutationLedger $ledger): array
    {
        $trashed = ModuleRecord::query()->onlyTrashed()->whereKey((int) $mutation->key)->first();
        $module = $trashed === null ? null : Module::query()->find($trashed->module_id);
        if ($trashed === null || $module === null || $this->access->denial($module, $user, 'delete') !== null || ! $this->access->mayChange($user, $trashed)) {
            return ['status' => 'gone'];
        }
        if ($ledger->find($mutation->id) !== null) {
            throw new MutationRaced;
        }

        $outcome = ['status' => 'applied', 'noop' => true];
        if (! $ledger->record($mutation->id, $caller, self::TABLE, $mutation->key, $outcome, Mutation::DELETE)) {
            throw new MutationRaced;
        }

        return $outcome;
    }

    // ---------------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------------

    private function user(Request $request): mixed
    {
        $user = $request->user();
        if ($user === null) {
            throw new RestException(401, 'PGRST302', 'Anonymous access is disabled', null, 'Sign in, then retry.');
        }

        return $user;
    }

    /**
     * The managed modules the caller may open now, by id (enabled, roles): the same test as the
     * record endpoints. Read once per request.
     *
     * @return array<int, Module>
     */
    private function openModules(Request $request): array
    {
        if ($this->modules !== null) {
            return $this->modules;
        }

        $user = $this->user($request);
        $this->modules = [];
        foreach (Module::query()->enabled()->get() as $module) {
            if ($this->access->denial($module, $user) === null) {
                $this->modules[$module->id] = $module;
            }
        }

        return $this->modules;
    }

    /**
     * The module's action and the creator-or-administrator rule of the record endpoints.
     *
     * @throws RestException
     */
    private function authorize(mixed $user, Module $module, ModuleRecord $record, string $action): void
    {
        if (($denial = $this->access->denial($module, $user, $action)) !== null) {
            throw new RestException(403, '42501', $denial['message']);
        }
        if (! $this->access->mayChange($user, $record)) {
            throw new RestException(403, '42501', 'You can only change the records you created.');
        }
    }

    /**
     * The flat row of a record: the columns of the record and one `data__<key>` per DECLARED field
     * the document holds.
     *
     * @return array<string, mixed>
     */
    private function render(ModuleRecord $record, Module $module): array
    {
        $row = [
            'id' => $record->id,
            'module_id' => $record->module_id,
            'created_by' => $record->created_by,
            'created_at' => optional($record->created_at)->toJSON(),
            'updated_at' => optional($record->updated_at)->toJSON(),
        ];
        $data = (array) ($record->data ?? []);
        foreach ($module->fieldMap() as $key => $_) {
            if (array_key_exists($key, $data) && Str::length(self::PREFIX.$key) <= self::COLUMN_MAX) {
                $row[self::PREFIX.$key] = $data[$key];
            }
        }

        return $row;
    }

    private function keyOf(string $column): string
    {
        return substr($column, strlen(self::PREFIX));
    }

    /**
     * Column names only: `data__<key>`. Decided from the mutation alone.
     *
     * @param  list<string>  $columns
     */
    private function assertDataColumns(array $columns, string $what): void
    {
        foreach ($columns as $column) {
            if (! str_starts_with($column, self::PREFIX) || strlen($column) <= strlen(self::PREFIX)) {
                throw new PushRefusal(403, '42501', "permission denied to change column module_records.{$column}", null, "Only the fields of a module may be set by a synchronised {$what}.");
            }
        }
    }

    /**
     * The module's CURRENT schema: a field that was removed or renamed while the device was offline
     * refuses the whole mutation, naming the fields, so the person can redo it from the new form.
     *
     * @param  array<string, mixed>  $columns
     * @param  array<string, array<string, mixed>>  $fields
     */
    private function assertDeclared(array $columns, array $fields): void
    {
        $missing = [];
        foreach (array_keys($columns) as $column) {
            if (! isset($fields[$this->keyOf($column)])) {
                $missing[] = $this->keyOf($column);
            }
        }
        if ($missing !== []) {
            throw new RestException(422, 'SYNC081', 'A field of this change no longer exists in the module.', implode(', ', $missing), 'The module was changed while the device was offline: redo the change from the current form.');
        }
    }

    /**
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    private function payload(array $columns): array
    {
        $payload = [];
        foreach ($columns as $column => $value) {
            $payload[$this->keyOf($column)] = $value;
        }

        return $payload;
    }
}
