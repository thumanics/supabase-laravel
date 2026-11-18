<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use App\Models\Module;
use App\Models\ModuleRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Step 7: the records of the runtime modules (`module_records`) as a synchronised
 * table served by App\Sync\ModuleRecordsSource: pull (visibility by module roles),
 * push (update / insert / delete, per-key merge of the document), the schema
 * changing while a device is offline, authorization per role, and the parity of
 * the validation with the records controller.
 */
class SyncModuleRecordsTest extends OfflineWriteTestCase
{
    private const TABLE = 'module_records';

    protected function tearDown(): void
    {
        DB::statement('delete from module_records');
        DB::statement('delete from modules where slug like ?', ['sync-%']);

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function module(string $slug = 'sync-invoices', array $overrides = []): Module
    {
        return Module::create(array_merge([
            'slug' => $slug,
            'label' => 'Invoices '.$slug,
            'label_singular' => 'Invoice',
            'data_source' => 'managed',
            'roles' => [],
            'is_enabled' => true,
            'actions' => ['create' => true, 'edit' => true, 'delete' => true, 'show' => true, 'search' => true],
            'fields' => [
                ['key' => 'reference', 'label' => 'Reference', 'type' => 'text', 'required' => true, 'unique' => true, 'order' => 0],
                ['key' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => false, 'order' => 1, 'options' => [['value' => 'draft', 'label' => 'Draft'], ['value' => 'paid', 'label' => 'Paid']]],
                ['key' => 'amount', 'label' => 'Amount', 'type' => 'number', 'required' => false, 'order' => 2, 'min' => 0, 'max' => 10000],
                ['key' => 'tags', 'label' => 'Tags', 'type' => 'multiselect', 'required' => false, 'order' => 3, 'options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]],
            ],
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function record(Module $module, array $data, ?User $by = null): ModuleRecord
    {
        return ModuleRecord::create(['module_id' => $module->id, 'data' => $data, 'created_by' => $by?->id]);
    }

    private function col(string $key): string
    {
        return 'data__'.$key;
    }

    public function test_the_pull_sends_flat_rows_with_the_declared_keys_of_the_modules_the_caller_may_open(): void
    {
        $user = $this->actingAsUser('user');
        $open = $this->module('sync-open');
        $closed = $this->module('sync-closed', ['roles' => ['admin']]);
        $off = $this->module('sync-off', ['is_enabled' => false]);
        $mine = $this->record($open, ['reference' => 'R1', 'amount' => 5, 'tags' => ['a'], 'ghost' => 'undeclared'], $user);
        $this->record($closed, ['reference' => 'SECRET']);
        $this->record($off, ['reference' => 'OFF']);

        $collected = [];
        $this->drain(self::TABLE, null, $collected);

        $rows = $collected[self::TABLE];
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame($mine->id, $row['id']);
        $this->assertSame($open->id, $row['module_id']);
        $this->assertSame('R1', $row['data__reference']);
        $this->assertSame(5, $row['data__amount']);
        $this->assertSame(['a'], $row['data__tags']);
        $this->assertArrayNotHasKey('data__ghost', $row, 'a key the schema does not declare is never sent');
        $this->assertArrayNotHasKey('data', $row, 'the document travels as columns, never as one blob');
        $this->assertSame('row_scoped', $this->pull(self::TABLE)->json('tables.'.self::TABLE.'.visibility'));
    }

    public function test_an_administrator_sees_the_modules_closed_to_other_roles(): void
    {
        $this->actingAsUser('admin');
        $closed = $this->module('sync-closed', ['roles' => ['admin']]);
        $this->record($closed, ['reference' => 'R1']);

        $this->assertCount(1, $this->pull(self::TABLE)->assertOk()->json('tables.'.self::TABLE.'.upserts'));
    }

    public function test_a_role_change_takes_the_records_away_and_the_pull_only_says_to_check(): void
    {
        $user = $this->actingAsUser('user');
        $module = $this->module('sync-roles');
        $record = $this->record($module, ['reference' => 'R1'], $user);
        $cursor = $this->drain(self::TABLE, null);

        $module->update(['roles' => ['admin']]);

        $response = $this->pull(self::TABLE, $cursor)->assertOk();
        $part = $response->json('tables.'.self::TABLE);
        $this->assertSame([], $part['upserts']);
        $this->assertArrayNotHasKey('removed', $part, 'a row_scoped table never names a key it does not return');

        // The check of the device: of the keys it holds, which does it still see?
        $this->getJson('/sync/v1/visible?table=module_records&keys='.$record->id)->assertOk()->assertJson(['keys' => []]);
        $record2 = $this->record($this->module('sync-open2'), ['reference' => 'R2'], $user);
        $this->getJson('/sync/v1/visible?table=module_records&keys='.$record->id.','.$record2->id)->assertOk()->assertJson(['keys' => [(string) $record2->id]]);
    }

    public function test_a_soft_deleted_record_leaves_the_pull_and_the_visible_check(): void
    {
        $user = $this->actingAsUser('user');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1'], $user);
        $cursor = $this->drain(self::TABLE, null);

        $record->delete();

        $part = $this->pull(self::TABLE, $cursor)->assertOk()->json('tables.'.self::TABLE);
        $this->assertSame([], $part['upserts']);
        $this->assertTrue($part['sweep']);
        $this->getJson('/sync/v1/visible?table=module_records&keys='.$record->id)->assertOk()->assertJson(['keys' => []]);
    }

    public function test_the_visible_check_is_for_sources_only_and_bounded(): void
    {
        $this->actingAsUser('user');

        $this->getJson('/sync/v1/visible?table=categories&keys=1')->assertStatus(404);
        $this->getJson('/sync/v1/visible?table=module_records&keys='.implode(',', range(1, 201)))->assertStatus(413);
        $this->getJson('/sync/v1/visible?table=module_records&keys=1;drop')->assertStatus(400);
        $this->getJson('/sync/v1/visible?table=module_records')->assertStatus(400);
    }

    public function test_two_people_editing_different_fields_of_one_record_merge_and_the_same_field_conflicts(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1', 'status' => 'draft', 'amount' => 5], $admin);

        // Somebody else changed the amount and the status meanwhile.
        $record->update(['data' => ['reference' => 'R1', 'status' => 'paid', 'amount' => 9]]);

        $result = $this->push([$this->updateOf(self::TABLE, $record->id,
            [$this->col('reference') => 'R1-edited', $this->col('amount') => 6],
            [$this->col('reference') => 'R1', $this->col('amount') => 5],
        )])->assertOk()->json('results.0');

        $this->assertSame('merged', $result['status']);
        $this->assertSame([$this->col('reference')], $result['applied'], 'the key nobody else touched is written');
        $this->assertSame([$this->col('amount')], array_keys($result['conflicts']));
        $this->assertSame(['mine' => 6, 'server' => 9, 'exposed' => true], $result['conflicts'][$this->col('amount')]);

        $data = $record->fresh()->data;
        $this->assertSame('R1-edited', $data['reference']);
        $this->assertSame('paid', $data['status'], 'the key the device did not touch keeps the other person\'s value');
        $this->assertSame(9, $data['amount']);
        $this->assertSame('R1-edited', $result['row']['data__reference']);
    }

    public function test_a_change_that_conflicts_on_every_key_writes_nothing(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1', 'amount' => 5], $admin);
        $record->update(['data' => ['reference' => 'R1', 'amount' => 9]]);

        $result = $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('amount') => 6], [$this->col('amount') => 5])])->assertOk()->json('results.0');

        $this->assertSame('conflict', $result['status']);
        $this->assertSame([$this->col('amount')], $result['columns']);
        $this->assertSame([$this->col('amount') => 9], $result['server']);
        $this->assertSame(9, $record->fresh()->data['amount']);
    }

    public function test_the_same_batch_sent_twice_changes_nothing_the_second_time(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1', 'amount' => 5], $admin);
        $mutation = $this->updateOf(self::TABLE, $record->id, [$this->col('amount') => 6], [$this->col('amount') => 5]);

        $this->assertSame('applied', $this->push([$mutation])->assertOk()->json('results.0.status'));
        $again = $this->push([$mutation])->assertOk()->json('results.0');

        $this->assertSame('duplicate', $again['status']);
        $this->assertSame('applied', $again['outcome']['status']);
        $this->assertSame(1, DB::table('sync_mutations')->where('table_name', self::TABLE)->count());
    }

    public function test_a_multiselect_travels_as_a_list_and_is_compared_as_one(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1', 'tags' => ['a']], $admin);

        $result = $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('tags') => ['a', 'b']], [$this->col('tags') => ['a']])])->assertOk()->json('results.0');

        $this->assertSame('applied', $result['status']);
        $this->assertSame(['a', 'b'], $record->fresh()->data['tags']);
        $nested = $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('tags') => [['nested']]], [$this->col('tags') => ['a']])])->assertOk()->json('results.0');
        $this->assertSame('rejected', $nested['status'], 'refused alone, not the whole batch');
    }

    public function test_a_record_created_offline_with_a_reserved_id_is_created_by_the_caller_and_the_id_is_spent_once(): void
    {
        $user = $this->actingAsUser('user');
        $module = $this->module();
        $ids = $this->reserved(3, self::TABLE);

        $mutation = $this->insertOf(self::TABLE, $ids[0], [$this->col('reference') => 'NEW-1', $this->col('amount') => 12]);
        $mutation['scope'] = $module->slug;
        $result = $this->push([$mutation])->assertOk()->json('results.0');

        $this->assertSame('applied', $result['status']);
        $this->assertSame($ids[0], $result['row']['id']);
        $record = ModuleRecord::query()->findOrFail($ids[0]);
        $this->assertSame($user->id, $record->created_by);
        $this->assertSame($module->id, $record->module_id);
        $this->assertEquals(['reference' => 'NEW-1', 'amount' => 12], $record->data);

        // The same id again, under a new mutation id: refused, never a second record.
        $second = $this->insertOf(self::TABLE, $ids[0], [$this->col('reference') => 'NEW-2']);
        $second['scope'] = $module->slug;
        $refused = $this->push([$second])->assertOk()->json('results.0');
        $this->assertSame('rejected', $refused['status']);
        $this->assertSame('SYNC050', $refused['error']['code']);

        // An id nobody reserved.
        $loose = $this->insertOf(self::TABLE, 999999, [$this->col('reference') => 'LOOSE']);
        $loose['scope'] = $module->slug;
        $this->assertSame('SYNC050', $this->push([$loose])->assertOk()->json('results.0.error.code'));
        $this->assertSame(1, ModuleRecord::query()->count());
    }

    public function test_a_creation_must_name_its_module_and_only_columns_of_a_document_are_accepted(): void
    {
        $this->actingAsUser('user');
        $module = $this->module();
        $ids = $this->reserved(3, self::TABLE);

        $noScope = $this->insertOf(self::TABLE, $ids[0], [$this->col('reference') => 'X']);
        $this->assertSame('SYNC082', $this->push([$noScope])->assertOk()->json('results.0.error.code'));

        $stray = $this->insertOf(self::TABLE, $ids[1], ['module_id' => 99, $this->col('reference') => 'X']);
        $stray['scope'] = $module->slug;
        $this->assertSame('42501', $this->push([$stray])->assertOk()->json('results.0.error.code'));

        $created = $this->insertOf(self::TABLE, $ids[2], ['created_by' => 1, $this->col('reference') => 'X']);
        $created['scope'] = $module->slug;
        $this->assertSame('rejected', $this->push([$created])->assertOk()->json('results.0.status'));

        // `scope` belongs to the tables the application serves itself.
        $category = $this->insertOf('categories', 1, ['name' => 'x']);
        $category['scope'] = 'sync-invoices';
        $this->assertSame('rejected', $this->push([$category])->assertOk()->json('results.0.status'));
        $this->assertSame(0, ModuleRecord::query()->count());
    }

    /**
     * The payload the records controller accepts is accepted by the push, and one it refuses is
     * refused with the same field: both go through ModuleRecordValidator.
     *
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function payloads(): array
    {
        return [
            'valid' => [['reference' => 'P-1', 'status' => 'paid', 'amount' => 10, 'tags' => ['a']], true],
            'missing required' => [['status' => 'paid'], false],
            'bad option' => [['reference' => 'P-2', 'status' => 'nope'], false],
            'number out of bounds' => [['reference' => 'P-3', 'amount' => 999999], false],
            'text where a number is expected' => [['reference' => 'P-4', 'amount' => 'abc'], false],
            'bad multiselect option' => [['reference' => 'P-5', 'tags' => ['zzz']], false],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('payloads')]
    public function test_the_validation_of_a_creation_is_the_one_of_the_records_endpoint(array $payload, bool $accepted): void
    {
        $this->actingAsUser('user');
        $module = $this->module();
        $online = $this->postJson('/api/modules/'.$module->slug.'/records', ['data' => $payload]);
        ModuleRecord::query()->delete();

        $ids = $this->reserved(2, self::TABLE);
        $values = [];
        foreach ($payload as $key => $value) {
            $values[$this->col($key)] = $value;
        }
        $mutation = $this->insertOf(self::TABLE, $ids[0], $values);
        $mutation['scope'] = $module->slug;
        $offline = $this->push([$mutation])->assertOk()->json('results.0');

        if ($accepted) {
            $online->assertStatus(201);
            $this->assertSame('applied', $offline['status']);

            return;
        }
        $this->assertSame(422, $online->status());
        $this->assertSame('rejected', $offline['status']);
        $this->assertSame('PT422', $offline['error']['code']);
        foreach (array_keys((array) $online->json('errors')) as $field) {
            $this->assertStringContainsString('"'.$field.'"', (string) $offline['error']['details'], 'the same field is named');
        }
    }

    public function test_the_validation_of_an_update_is_the_one_of_the_records_endpoint(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1', 'amount' => 5], $admin);
        $this->record($module, ['reference' => 'TAKEN'], $admin);

        // A unique field: the same refusal on both paths.
        $this->patchJson('/api/modules/'.$module->slug.'/records/'.$record->id, ['data' => ['reference' => 'TAKEN']])->assertStatus(422);
        $offline = $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('reference') => 'TAKEN'], [$this->col('reference') => 'R1'])])->assertOk()->json('results.0');
        $this->assertSame('rejected', $offline['status']);
        $this->assertSame('R1', $record->fresh()->data['reference']);

        // The bound of a number.
        $this->patchJson('/api/modules/'.$module->slug.'/records/'.$record->id, ['data' => ['amount' => 20000]])->assertStatus(422);
        $bound = $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('amount') => 20000], [$this->col('amount') => 5])])->assertOk()->json('results.0');
        $this->assertSame('rejected', $bound['status']);
        $this->assertSame(5, $record->fresh()->data['amount']);
    }

    public function test_a_field_removed_while_the_device_was_offline_refuses_the_change_and_names_it(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1', 'status' => 'draft'], $admin);
        $ids = $this->reserved(2, self::TABLE);

        // The module loses `status` and `tags`.
        $module->update(['fields' => array_values(array_filter($module->fields, fn (array $f): bool => in_array($f['key'], ['reference', 'amount'], true)))]);

        $update = $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('status') => 'paid'], [$this->col('status') => 'draft'])])->assertOk()->json('results.0');
        $this->assertSame('rejected', $update['status']);
        $this->assertSame('SYNC081', $update['error']['code']);
        $this->assertSame('status', $update['error']['details']);
        $this->assertSame('draft', $record->fresh()->data['status'] ?? 'draft');

        $insert = $this->insertOf(self::TABLE, $ids[0], [$this->col('reference') => 'N', $this->col('tags') => ['a']]);
        $insert['scope'] = $module->slug;
        $this->assertSame('SYNC081', $this->push([$insert])->assertOk()->json('results.0.error.code'));

        // The pull no longer sends the removed key.
        $row = $this->pull(self::TABLE)->assertOk()->json('tables.'.self::TABLE.'.upserts.0');
        $this->assertArrayNotHasKey('data__status', $row);
    }

    public function test_a_field_whose_type_changed_is_validated_by_the_new_type(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1', 'amount' => 5], $admin);

        $fields = $module->fields;
        foreach ($fields as &$field) {
            if ($field['key'] === 'amount') {
                $field['type'] = 'email';
                unset($field['min'], $field['max']);
            }
        }
        $module->update(['fields' => $fields]);

        $result = $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('amount') => 7], [$this->col('amount') => 5])])->assertOk()->json('results.0');
        $this->assertSame('rejected', $result['status']);
        $this->assertSame('PT422', $result['error']['code']);
    }

    public function test_a_disabled_or_deleted_module_refuses_a_creation_and_the_rows_are_gone(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1'], $admin);
        $ids = $this->reserved(2, self::TABLE);

        $module->update(['is_enabled' => false]);

        $insert = $this->insertOf(self::TABLE, $ids[0], [$this->col('reference') => 'N']);
        $insert['scope'] = $module->slug;
        $refused = $this->push([$insert])->assertOk()->json('results.0');
        $this->assertSame('SYNC080', $refused['error']['code']);

        $this->assertSame('gone', $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('reference') => 'X'], [$this->col('reference') => 'R1'])])->assertOk()->json('results.0.status'));
        $this->assertSame('gone', $this->push([$this->deleteOf(self::TABLE, $record->id)])->assertOk()->json('results.0.status'));
        $this->assertSame('R1', $record->fresh()->data['reference']);
        $this->assertSame([], $this->pull(self::TABLE)->json('tables.'.self::TABLE.'.upserts'), 'the records of a disabled module are not sent');

        $module->delete();
        $this->assertSame('SYNC080', $this->push([array_merge($insert, ['id' => (string) Str::uuid()])])->assertOk()->json('results.0.error.code'));
    }

    public function test_a_module_closed_to_the_role_answers_like_a_module_that_does_not_exist(): void
    {
        $user = $this->actingAsUser('user');
        $closed = $this->module('sync-closed', ['roles' => ['admin']]);
        $this->module('sync-open');
        $record = $this->record($closed, ['reference' => 'R1'], $user);
        $ids = $this->reserved(2, self::TABLE);

        $this->assertSame('gone', $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('reference') => 'X'], [$this->col('reference') => 'R1'])])->assertOk()->json('results.0.status'));
        $this->assertSame('gone', $this->push([$this->updateOf(self::TABLE, 987654, [$this->col('reference') => 'X'], [$this->col('reference') => 'R1'])])->assertOk()->json('results.0.status'));

        $insert = $this->insertOf(self::TABLE, $ids[0], [$this->col('reference') => 'N']);
        $insert['scope'] = 'sync-closed';
        $closedAnswer = $this->push([$insert])->assertOk()->json('results.0.error');
        $insert['scope'] = 'sync-nope';
        $insert['id'] = (string) Str::uuid();
        $missingAnswer = $this->push([$insert])->assertOk()->json('results.0.error');
        $this->assertSame($missingAnswer['code'], $closedAnswer['code']);
        $this->assertSame($missingAnswer['message'], $closedAnswer['message']);
        $this->assertSame('R1', $record->fresh()->data['reference']);
    }

    public function test_only_the_creator_or_an_administrator_changes_or_deletes_a_record_and_the_module_actions_are_kept(): void
    {
        $author = $this->makeUser('user');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1', 'amount' => 1], $author);

        // Another member: sees the record, may not change it (the endpoint answers 403 as well).
        $other = $this->makeUser('user');
        Sanctum::actingAs($other);
        $this->patchJson('/api/modules/'.$module->slug.'/records/'.$record->id, ['data' => ['amount' => 2]])->assertStatus(403);
        $update = $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('amount') => 2], [$this->col('amount') => 1])])->assertOk()->json('results.0');
        $this->assertSame('rejected', $update['status']);
        $this->assertSame('42501', $update['error']['code']);
        $delete = $this->push([$this->deleteOf(self::TABLE, $record->id)])->assertOk()->json('results.0');
        $this->assertSame('rejected', $delete['status']);
        $this->assertSame(1, $record->fresh()->data['amount']);

        // The author may.
        Sanctum::actingAs($author);
        $this->assertSame('applied', $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('amount') => 3], [$this->col('amount') => 1])])->assertOk()->json('results.0.status'));

        // An administrator may.
        $this->actingAsUser('admin');
        $this->assertSame('applied', $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('amount') => 4], [$this->col('amount') => 3])])->assertOk()->json('results.0.status'));

        // The module closes its `edit` and `delete` actions.
        $module->update(['actions' => ['create' => true, 'edit' => false, 'delete' => false]]);
        $this->patchJson('/api/modules/'.$module->slug.'/records/'.$record->id, ['data' => ['amount' => 5]])->assertStatus(403);
        $this->assertSame('rejected', $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('amount') => 5], [$this->col('amount') => 4])])->assertOk()->json('results.0.status'));
        $this->assertSame('rejected', $this->push([$this->deleteOf(self::TABLE, $record->id)])->assertOk()->json('results.0.status'));
        $this->assertSame(4, $record->fresh()->data['amount']);
    }

    public function test_a_creation_is_refused_when_the_module_closes_the_create_action(): void
    {
        $this->actingAsUser('admin');
        $module = $this->module('sync-readonly', ['actions' => ['create' => false, 'edit' => true, 'delete' => true]]);
        // Reserving is refused as well: no module lets this account create anything... but the invoices one does.
        $this->reserve(self::TABLE, 2)->assertStatus(403);
        $open = $this->module('sync-open');
        $ids = $this->reserved(2, self::TABLE);

        $insert = $this->insertOf(self::TABLE, $ids[0], [$this->col('reference') => 'N']);
        $insert['scope'] = $module->slug;
        $this->assertSame('42501', $this->push([$insert])->assertOk()->json('results.0.error.code'));
        $insert['scope'] = $open->slug;
        $insert['id'] = (string) Str::uuid();
        $this->assertSame('applied', $this->push([$insert])->assertOk()->json('results.0.status'));
    }

    public function test_a_delete_is_a_soft_delete_compared_with_its_base_and_a_second_one_is_quiet(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1', 'amount' => 5], $admin);
        $record->update(['data' => ['reference' => 'R1', 'amount' => 9]]);

        $conflict = $this->push([$this->deleteOf(self::TABLE, $record->id, [$this->col('amount') => 5])])->assertOk()->json('results.0');
        $this->assertSame('conflict', $conflict['status']);
        $this->assertSame([$this->col('amount')], $conflict['columns']);
        $this->assertNull($record->fresh()->deleted_at);

        $this->assertSame('applied', $this->push([$this->deleteOf(self::TABLE, $record->id, [$this->col('amount') => 9])])->assertOk()->json('results.0.status'));
        $this->assertNotNull(ModuleRecord::withTrashed()->find($record->id)->deleted_at);

        $again = $this->push([$this->deleteOf(self::TABLE, $record->id)])->assertOk()->json('results.0');
        $this->assertSame('applied', $again['status']);
        $this->assertTrue($again['noop']);
    }

    public function test_a_record_created_offline_edited_then_deleted_in_one_batch_keeps_the_order(): void
    {
        $this->actingAsUser('user');
        $module = $this->module();
        $ids = $this->reserved(2, self::TABLE);

        $insert = $this->insertOf(self::TABLE, $ids[0], [$this->col('reference') => 'CHAIN']);
        $insert['scope'] = $module->slug;
        $results = $this->push([
            $insert,
            $this->updateOf(self::TABLE, $ids[0], [$this->col('amount') => 3], [$this->col('amount') => null]),
            $this->deleteOf(self::TABLE, $ids[0]),
        ])->assertOk()->json('results');

        $this->assertSame(['applied', 'applied', 'applied'], array_column($results, 'status'));
        $this->assertNotNull(ModuleRecord::withTrashed()->find($ids[0])->deleted_at);
    }

    public function test_a_failed_creation_takes_the_changes_that_follow_it_down_with_a_dependency_error(): void
    {
        $this->actingAsUser('user');
        $module = $this->module();
        $ids = $this->reserved(2, self::TABLE);

        $insert = $this->insertOf(self::TABLE, $ids[0], [$this->col('status') => 'nope']);
        $insert['scope'] = $module->slug;
        $results = $this->push([$insert, $this->updateOf(self::TABLE, $ids[0], [$this->col('amount') => 3], [$this->col('amount') => null])])->assertOk()->json('results');

        $this->assertSame('rejected', $results[0]['status']);
        $this->assertSame('SYNC070', $results[1]['error']['code']);
    }

    public function test_the_ledger_of_a_module_mutation_holds_no_record_data(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'TOP-SECRET', 'amount' => 5], $admin);
        $record->update(['data' => ['reference' => 'TOP-SECRET', 'amount' => 9]]);

        $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('amount') => 6, $this->col('reference') => 'CHANGED-SECRET'], [$this->col('amount') => 5, $this->col('reference') => 'TOP-SECRET'])])->assertOk();

        $ledger = (string) DB::table('sync_mutations')->where('table_name', self::TABLE)->value('outcome');
        $this->assertStringNotContainsString('SECRET', $ledger);
        $this->assertStringNotContainsString('"6"', $ledger);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function wideFields(int $count): array
    {
        $fields = [];
        for ($i = 1; $i <= $count; $i++) {
            $fields[] = ['key' => 'f'.$i, 'label' => 'F'.$i, 'type' => 'text', 'required' => false, 'order' => $i];
        }

        return $fields;
    }

    public function test_a_module_of_31_fields_is_created_and_edited_offline_and_a_hundred_fit(): void
    {
        $this->actingAsUser('admin');
        $module = $this->module('sync-wide', ['fields' => $this->wideFields(100)]);
        $ids = $this->reserved(2, self::TABLE);

        $values = [];
        for ($i = 1; $i <= 31; $i++) {
            $values[$this->col('f'.$i)] = 'v'.$i;
        }
        $insert = $this->insertOf(self::TABLE, $ids[0], $values);
        $insert['scope'] = $module->slug;
        $this->assertSame('applied', $this->push([$insert])->assertOk()->json('results.0.status'));

        $changes = [];
        $base = [];
        for ($i = 1; $i <= 100; $i++) {
            $changes[$this->col('f'.$i)] = 'w'.$i;
            $base[$this->col('f'.$i)] = $i <= 31 ? 'v'.$i : null;
        }
        $this->assertSame('applied', $this->push([$this->updateOf(self::TABLE, $ids[0], $changes, $base)])->assertOk()->json('results.0.status'));
        $this->assertCount(100, ModuleRecord::query()->findOrFail($ids[0])->data);

        $row = $this->pull(self::TABLE)->assertOk()->json('tables.'.self::TABLE.'.upserts.0');
        $this->assertSame('w100', $row['data__f100']);

        // A mutation above the limit of the table is refused alone.
        $changes['data__f101'] = 'x';
        $this->assertSame('SYNC033', $this->push([$this->updateOf(self::TABLE, $ids[0], $changes, $base)])->assertOk()->json('results.0.error.code'));
    }

    public function test_an_oversized_mutation_is_refused_alone_and_the_valid_ones_of_the_batch_are_applied(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1', 'amount' => 1], $admin);
        $category = $this->category('mixed');
        $ids = $this->reserved(2, self::TABLE);

        $huge = [];
        for ($i = 1; $i <= 101; $i++) {
            $huge[$this->col('k'.$i)] = 'x';
        }
        $oversized = $this->insertOf(self::TABLE, $ids[0], $huge);
        $oversized['scope'] = $module->slug;

        $results = $this->push([
            $this->updateOf(self::TABLE, $record->id, [$this->col('amount') => 2], [$this->col('amount') => 1]),
            $oversized,
            $this->updateOf('categories', $category->id, ['name' => 'sync-test-mixed-2'], ['name' => $category->name]),
        ])->assertOk()->json('results');

        $this->assertSame(['applied', 'rejected', 'applied'], array_column($results, 'status'));
        $this->assertSame('SYNC033', $results[1]['error']['code']);
        $this->assertSame(2, $record->fresh()->data['amount']);
        $this->assertSame('sync-test-mixed-2', $category->fresh()->name);
        $this->assertSame(0, DB::table('sync_mutations')->where('id', $oversized['id'])->count());
    }

    public function test_a_field_key_that_does_not_fit_a_synchronised_column_is_refused_when_the_module_is_defined(): void
    {
        $this->actingAsUser('admin');
        $fields = [['key' => str_repeat('a', 58), 'label' => 'Long', 'type' => 'text', 'required' => false, 'showInTable' => true, 'order' => 0]];

        $this->postJson('/api/modules', ['slug' => 'sync-longkey', 'label' => 'Long', 'data_source' => 'managed', 'fields' => $fields])->assertStatus(422);

        $fields[0]['key'] = str_repeat('a', 57);
        $this->postJson('/api/modules', ['slug' => 'sync-longkey', 'label' => 'Long', 'data_source' => 'managed', 'fields' => $fields])->assertSuccessful();
    }

    public function test_a_multiselect_that_changed_on_the_server_makes_a_deletion_a_conflict(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1', 'tags' => ['a']], $admin);
        $record->update(['data' => ['reference' => 'R1', 'tags' => ['a', 'b']]]);

        $conflict = $this->push([$this->deleteOf(self::TABLE, $record->id, [$this->col('tags') => ['a']])])->assertOk()->json('results.0');
        $this->assertSame('conflict', $conflict['status']);
        $this->assertSame([$this->col('tags')], $conflict['columns']);
        $this->assertNull($record->fresh()->deleted_at);

        $this->assertSame('applied', $this->push([$this->deleteOf(self::TABLE, $record->id, [$this->col('tags') => ['a', 'b']])])->assertOk()->json('results.0.status'));
    }

    public function test_the_visible_check_follows_the_allow_list_of_pull_push_and_reserve(): void
    {
        $this->actingAsUser('user');
        $record = $this->record($this->module(), ['reference' => 'R1']);

        // The list form of the configuration (every table row_scoped) works.
        config(['sync.tables' => ['categories', self::TABLE]]);
        $this->getJson('/sync/v1/visible?table=module_records&keys='.$record->id)->assertOk();

        // A table that must never be synchronised is refused, whatever the configuration lists.
        config(['sync.never' => [...config('sync.never'), self::TABLE]]);
        $this->getJson('/sync/v1/visible?table=module_records&keys='.$record->id)->assertStatus(403)->assertJsonPath('code', 'SYNC001');
        config(['sync.never' => array_values(array_diff(config('sync.never'), [self::TABLE]))]);

        // Not configured: not found.
        config(['sync.tables' => ['categories']]);
        $this->getJson('/sync/v1/visible?table=module_records&keys='.$record->id)->assertStatus(404);
    }

    public function test_the_journal_records_the_changes_of_the_module_records(): void
    {
        $admin = $this->actingAsUser('admin');
        $module = $this->module();
        $record = $this->record($module, ['reference' => 'R1'], $admin);
        $this->push([$this->updateOf(self::TABLE, $record->id, [$this->col('reference') => 'R2'], [$this->col('reference') => 'R1'])])->assertOk();

        $entries = $this->journal(self::TABLE);
        $this->assertGreaterThanOrEqual(2, count($entries));
        $this->assertSame((string) $record->id, $entries[0]->row_key);
    }
}
