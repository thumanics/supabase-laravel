<?php

declare(strict_types=1);

namespace Tests\Feature\Modules;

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
 * The bucket of the `file` fields of the modules: private, open to member uploads, capped. Whatever the form
 * sends (at once or later, from the queue of an offline device) the server applies the bucket rules.
 */
class ModuleFilesBucketTest extends TestCase
{
    use RefreshDatabase;

    private const BUCKET = 'module-files';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('supabase-storage.disk'));

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_the_bucket_is_private_open_to_members_and_capped(): void
    {
        $bucket = DB::table('storage_buckets')->where('id', self::BUCKET)->first();

        $this->assertNotNull($bucket);
        $this->assertFalse((bool) $bucket->public);
        $this->assertTrue((bool) $bucket->allow_member_uploads);
        $this->assertSame(10 * 1024 * 1024, (int) $bucket->file_size_limit);
    }

    public function test_a_member_uploads_and_reads_back_their_own_file(): void
    {
        $this->signIn();

        $this->post('/storage/v1/object/'.self::BUCKET.'/modules/9b2f6a3e-aaaa-4bbb-8ccc-0123456789ab-notes.txt', [
            'file' => UploadedFile::fake()->createWithContent('notes.txt', 'field notes'),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->get('/storage/v1/object/authenticated/'.self::BUCKET.'/modules/9b2f6a3e-aaaa-4bbb-8ccc-0123456789ab-notes.txt')
            ->assertOk();
    }

    public function test_another_member_cannot_read_it_and_cannot_overwrite_it(): void
    {
        $name = 'modules/11111111-aaaa-4bbb-8ccc-0123456789ab-private.txt';

        $this->signIn()->post('/storage/v1/object/'.self::BUCKET.'/'.$name, [
            'file' => UploadedFile::fake()->createWithContent('private.txt', 'mine'),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->signIn()->get('/storage/v1/object/authenticated/'.self::BUCKET.'/'.$name)->assertNotFound();

        // The same name from another account never replaces the first object (the name is the reference).
        $this->post('/storage/v1/object/'.self::BUCKET.'/'.$name, [
            'file' => UploadedFile::fake()->createWithContent('private.txt', 'theirs'),
        ], ['Accept' => 'application/json', 'x-upsert' => 'true'])->assertForbidden();
    }

    public function test_a_file_over_the_bucket_cap_is_refused(): void
    {
        $this->signIn()->post('/storage/v1/object/'.self::BUCKET.'/modules/22222222-aaaa-4bbb-8ccc-0123456789ab-big.txt', [
            'file' => UploadedFile::fake()->createWithContent('big.txt', str_repeat('a', 10 * 1024 * 1024 + 1)),
        ], ['Accept' => 'application/json'])->assertStatus(413);
    }

    private function signIn(): static
    {
        $user = User::factory()->create(['otp_enabled' => false]);
        $user->assignRole('user');

        $this->app->forgetScopedInstances();
        Sanctum::actingAs($user);

        return $this;
    }
}
