<?php

declare(strict_types=1);

namespace Tests\Feature\Modules;

use App\Models\Module;
use App\Models\ModuleRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Whoever may read a module record reads the files that record references in its `file` fields, and nobody else:
 * the SELECT policy of `storage_objects` calls public.can_read_module_file(), which follows the link table
 * `module_record_files` kept by triggers (migration add_module_file_read_access). Writes stay with the uploader.
 */
class ModuleFilesReadAccessTest extends TestCase
{
    use RefreshDatabase;

    private const BUCKET = 'module-files';

    private const NAME = 'modules/33333333-aaaa-4bbb-8ccc-0123456789ab-contract.txt';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('supabase-storage.disk'));

        foreach (['admin', 'user', 'staff'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_a_member_allowed_on_the_module_reads_and_signs_the_file_of_a_record(): void
    {
        $owner = $this->member();
        $reader = $this->member();
        $this->upload($owner, self::NAME);
        $this->record($this->module(), $owner, ['doc' => self::BUCKET.'/'.self::NAME]);

        $this->as($reader)->get($this->objectUrl(self::NAME))->assertOk();
        $this->as($reader)->postJson('/storage/v1/object/sign/'.self::BUCKET.'/'.self::NAME, ['expiresIn' => 60])
            ->assertOk()
            ->assertJsonStructure(['signedURL']);
    }

    public function test_the_record_created_through_the_api_shares_its_file(): void
    {
        $owner = $this->member();
        $reader = $this->member();
        $this->module();
        $this->upload($owner, self::NAME);

        $this->as($owner)->postJson('/api/modules/contracts/records', ['title' => 'A', 'doc' => self::BUCKET.'/'.self::NAME])
            ->assertCreated();

        $this->as($reader)->get($this->objectUrl(self::NAME))->assertOk();
    }

    public function test_a_user_without_access_to_the_module_gets_nothing(): void
    {
        $owner = $this->member();
        $outsider = $this->member();
        $this->upload($owner, self::NAME);
        $this->record($this->module(['roles' => ['staff']]), $owner, ['doc' => self::BUCKET.'/'.self::NAME]);

        $this->as($outsider)->get($this->objectUrl(self::NAME))->assertNotFound();
        $this->as($outsider)->postJson('/storage/v1/object/sign/'.self::BUCKET.'/'.self::NAME, ['expiresIn' => 60])
            ->assertNotFound();

        $staff = $this->member('staff');
        $this->as($staff)->get($this->objectUrl(self::NAME))->assertOk();
    }

    public function test_a_disabled_module_closes_its_files_to_the_readers(): void
    {
        $owner = $this->member();
        $reader = $this->member();
        $this->upload($owner, self::NAME);
        $module = $this->module();
        $this->record($module, $owner, ['doc' => self::BUCKET.'/'.self::NAME]);

        $module->update(['is_enabled' => false]);

        $this->as($reader)->get($this->objectUrl(self::NAME))->assertNotFound();
        $this->as($owner)->get($this->objectUrl(self::NAME))->assertOk();
    }

    public function test_a_file_no_record_references_stays_with_its_uploader(): void
    {
        $owner = $this->member();
        $reader = $this->member();
        $this->upload($owner, self::NAME);
        $this->record($this->module(), $owner, ['title' => 'nothing attached']);

        $this->as($reader)->get($this->objectUrl(self::NAME))->assertNotFound();
        $this->as($owner)->get($this->objectUrl(self::NAME))->assertOk();
    }

    public function test_a_reference_in_a_field_that_is_not_a_file_grants_nothing(): void
    {
        $owner = $this->member();
        $reader = $this->member();
        $this->upload($owner, self::NAME);
        $this->record($this->module(), $owner, ['note' => self::BUCKET.'/'.self::NAME]);

        $this->as($reader)->get($this->objectUrl(self::NAME))->assertNotFound();
    }

    public function test_a_substring_or_a_longer_value_grants_nothing(): void
    {
        $owner = $this->member();
        $reader = $this->member();
        $this->upload($owner, self::NAME);
        $module = $this->module();

        $this->record($module, $owner, ['doc' => 'see '.self::BUCKET.'/'.self::NAME]);
        $this->record($module, $owner, ['doc' => self::BUCKET.'/'.self::NAME.'.bak']);
        $this->record($module, $owner, ['doc' => 'other-bucket/'.self::NAME]);
        $this->record($module, $owner, ['doc' => strtoupper(self::BUCKET).'/'.self::NAME]);

        $this->as($reader)->get($this->objectUrl(self::NAME))->assertNotFound();
    }

    public function test_the_access_is_gone_when_the_record_is_deleted_or_the_field_changes(): void
    {
        $owner = $this->member();
        $reader = $this->member();
        $this->upload($owner, self::NAME);
        $module = $this->module();
        $record = $this->record($module, $owner, ['doc' => self::BUCKET.'/'.self::NAME]);

        $this->as($reader)->get($this->objectUrl(self::NAME))->assertOk();

        $record->update(['data' => ['title' => 'A', 'doc' => null]]);
        $this->as($reader)->get($this->objectUrl(self::NAME))->assertNotFound();

        $record->update(['data' => ['title' => 'A', 'doc' => self::BUCKET.'/'.self::NAME]]);
        $this->as($reader)->get($this->objectUrl(self::NAME))->assertOk();

        $record->delete();
        $this->as($reader)->get($this->objectUrl(self::NAME))->assertNotFound();

        $record->restore();
        $this->as($reader)->get($this->objectUrl(self::NAME))->assertOk();

        $record->forceDelete();
        $this->assertSame(0, DB::table('module_record_files')->count());
        $this->as($reader)->get($this->objectUrl(self::NAME))->assertNotFound();
    }

    public function test_a_field_that_stops_being_a_file_stops_sharing(): void
    {
        $owner = $this->member();
        $reader = $this->member();
        $this->upload($owner, self::NAME);
        $module = $this->module();
        $this->record($module, $owner, ['doc' => self::BUCKET.'/'.self::NAME]);

        $fields = $module->fields;
        foreach ($fields as &$field) {
            if ($field['key'] === 'doc') {
                $field['type'] = 'text';
            }
        }
        unset($field);
        $module->update(['fields' => $fields]);

        $this->as($reader)->get($this->objectUrl(self::NAME))->assertNotFound();
    }

    public function test_the_backfill_rule_reads_the_existing_records(): void
    {
        $owner = $this->member();
        $module = $this->module();
        $this->record($module, $owner, ['doc' => self::BUCKET.'/'.self::NAME]);

        DB::table('module_record_files')->delete();
        $this->assertSame(0, DB::table('module_record_files')->count());

        $migration = require database_path('migrations/2026_11_19_180000_add_module_file_read_access.php');
        $method = new \ReflectionMethod($migration, 'backfill');
        $method->invoke($migration);

        $this->assertSame(
            [self::NAME],
            DB::table('module_record_files')->where('bucket', self::BUCKET)->pluck('name')->all(),
        );
    }

    public function test_nobody_overwrites_or_deletes_the_object_of_another_user(): void
    {
        $owner = $this->member();
        $reader = $this->member();
        $this->upload($owner, self::NAME);
        $this->record($this->module(), $owner, ['doc' => self::BUCKET.'/'.self::NAME]);

        $this->as($reader)->post('/storage/v1/object/'.self::BUCKET.'/'.self::NAME, [
            'file' => UploadedFile::fake()->createWithContent('contract.txt', 'theirs'),
        ], ['Accept' => 'application/json', 'x-upsert' => 'true'])->assertForbidden();

        $this->as($reader)->deleteJson('/storage/v1/object/'.self::BUCKET.'/'.self::NAME);
        $this->assertSame(1, DB::table('storage_objects')->where('bucket_id', self::BUCKET)->where('name', self::NAME)->count());

        $this->as($owner)->get($this->objectUrl(self::NAME))->assertOk();
    }

    public function test_naming_the_object_of_another_user_is_refused_and_opens_nothing(): void
    {
        $owner = $this->member();
        $writer = $this->member();
        $reader = $this->member();
        $this->upload($owner, self::NAME);
        $this->module();

        $this->as($writer)->postJson('/api/modules/contracts/records', ['title' => 'Stolen', 'doc' => self::BUCKET.'/'.self::NAME])
            ->assertStatus(422)
            ->assertJsonValidationErrors('doc');

        // The database path (no validation: sync, REST, direct SQL) links the claim but never backs it.
        $this->record(Module::query()->firstOrFail(), $writer, ['doc' => self::BUCKET.'/'.self::NAME]);

        $this->as($writer)->get($this->objectUrl(self::NAME))->assertNotFound();
        $this->as($reader)->get($this->objectUrl(self::NAME))->assertNotFound();
        $this->as($reader)->postJson('/storage/v1/object/sign/'.self::BUCKET.'/'.self::NAME, ['expiresIn' => 60])->assertNotFound();
    }

    public function test_a_reference_the_writer_can_read_can_be_copied_into_another_record(): void
    {
        $owner = $this->member();
        $copier = $this->member();
        $copier->assignRole('staff');
        $staff = $this->member('staff');
        $this->upload($owner, self::NAME);
        $source = $this->record($this->module(['roles' => ['user']]), $owner, ['doc' => self::BUCKET.'/'.self::NAME]);
        $this->module(['slug' => 'archive', 'label' => 'Archive', 'roles' => ['staff']]);

        $this->as($staff)->get($this->objectUrl(self::NAME))->assertNotFound();

        $this->as($copier)->postJson('/api/modules/archive/records', ['title' => 'Copy', 'doc' => self::BUCKET.'/'.self::NAME])
            ->assertCreated();

        $this->as($staff)->get($this->objectUrl(self::NAME))->assertOk();

        $source->delete();
        $this->as($staff)->get($this->objectUrl(self::NAME))->assertNotFound();
    }

    public function test_a_file_uploaded_after_its_record_is_shared_once_it_exists(): void
    {
        $owner = $this->member();
        $reader = $this->member();
        $this->record($this->module(), $owner, ['doc' => self::BUCKET.'/'.self::NAME]);

        $this->upload($owner, self::NAME);

        $this->as($reader)->get($this->objectUrl(self::NAME))->assertOk();
    }

    public function test_the_link_table_is_closed_to_the_signed_in_roles(): void
    {
        $this->assertSame(
            0,
            (int) DB::selectOne(
                "select count(*) as n from information_schema.role_table_grants where table_name = 'module_record_files' and grantee in ('anon', 'authenticated')",
            )->n,
        );
    }

    private function objectUrl(string $name): string
    {
        return '/storage/v1/object/authenticated/'.self::BUCKET.'/'.$name;
    }

    private function member(string $role = 'user'): User
    {
        $user = User::factory()->create(['otp_enabled' => false]);
        $user->assignRole($role);

        return $user;
    }

    private function as(User $user): static
    {
        $this->app->forgetScopedInstances();
        Sanctum::actingAs($user);

        return $this;
    }

    private function upload(User $user, string $name): void
    {
        $this->as($user)->post('/storage/v1/object/'.self::BUCKET.'/'.$name, [
            'file' => UploadedFile::fake()->createWithContent('contract.txt', 'contract'),
        ], ['Accept' => 'application/json'])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function record(Module $module, User $user, array $data): ModuleRecord
    {
        return ModuleRecord::create([
            'module_id' => $module->id,
            'data' => $data + ['title' => 'A'],
            'created_by' => $user->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function module(array $overrides = []): Module
    {
        return Module::create(array_merge([
            'slug' => 'contracts',
            'label' => 'Contracts',
            'label_singular' => 'Contract',
            'data_source' => 'managed',
            'roles' => [],
            'is_enabled' => true,
            'actions' => ['create' => true, 'edit' => true, 'delete' => true, 'show' => true, 'search' => true],
            'fields' => [
                ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true, 'order' => 0],
                ['key' => 'doc', 'label' => 'Document', 'type' => 'file', 'required' => false, 'order' => 1],
                ['key' => 'note', 'label' => 'Note', 'type' => 'text', 'required' => false, 'order' => 2],
            ],
        ], $overrides));
    }
}
