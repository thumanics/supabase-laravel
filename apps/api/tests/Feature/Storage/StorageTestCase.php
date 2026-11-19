<?php

namespace Tests\Feature\Storage;

use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Storage\Models\Bucket;
use Tests\TestCase;

/**
 * Shared fixtures for the /storage/v1 feature tests: a faked storage disk,
 * an owner, another user and an admin, and helpers for raw / multipart calls.
 *
 * The suite runs in the authorization mode of the environment
 * (SUPABASE_STORAGE_RLS, RLS by default in apps/api). A class whose tests
 * only make sense in one mode sets $storageRlsMode: the application is then
 * booted in that mode whatever the environment says, so both
 * `SUPABASE_STORAGE_RLS=true` and `=false` runs are green.
 */
abstract class StorageTestCase extends TestCase
{
    use RefreshDatabase;

    /**
     * true: RLS mode (and the rls package on), false: Laravel policies,
     * null: the mode of the environment.
     */
    protected ?bool $storageRlsMode = null;

    /** @var array<string, array{0: mixed, 1: mixed, 2: string|false}> */
    private array $savedEnvironment = [];

    protected const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    protected User $owner;

    protected User $other;

    protected User $admin;

    protected function setUp(): void
    {
        if ($this->storageRlsMode !== null) {
            $this->setEnvironment('SUPABASE_STORAGE_RLS', $this->storageRlsMode ? 'true' : 'false');

            if ($this->storageRlsMode) {
                $this->setEnvironment('RLS_ENABLED', 'true');
            }
        }

        parent::setUp();

        Storage::fake((string) config('supabase-storage.disk'));

        // These tests describe the package on an application that stores
        // nothing yet: the bucket and the object policies the chat adds
        // (migration add_chat_reactions_and_attachments, covered by
        // tests/Feature/Chat) are put aside for the test.
        // The bucket of the module file fields (migration create_module_files_bucket, tests/Feature/Modules) too.
        DB::table('storage_buckets')->whereIn('id', [(string) config('chat.attachments.bucket'), 'module-files'])->delete();
        foreach (['select', 'insert', 'update'] as $command) {
            Rls::dropPolicy('storage_objects', "chat_attachments_{$command}_member");
        }
        Rls::dropPolicy('storage_objects', 'module_files_select_record_reader');

        Role::findOrCreate('user', 'api');
        Role::findOrCreate('admin', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->owner = $this->makeUser('user');
        $this->other = $this->makeUser('user');
        $this->admin = $this->makeUser('admin');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->savedEnvironment as $name => [$server, $env, $putenv]) {
            $this->restoreVariable($_SERVER, $name, $server);
            $this->restoreVariable($_ENV, $name, $env);
            putenv($putenv === false ? $name : "{$name}={$putenv}");
        }

        $this->savedEnvironment = [];
    }

    /**
     * Environment variable read when the application boots (config files),
     * restored after the test.
     */
    private function setEnvironment(string $name, string $value): void
    {
        $this->savedEnvironment[$name] ??= [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];

        $_SERVER[$name] = $value;
        $_ENV[$name] = $value;
        putenv("{$name}={$value}");
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    private function restoreVariable(array &$variables, string $name, mixed $value): void
    {
        if ($value === null) {
            unset($variables[$name]);

            return;
        }

        $variables[$name] = $value;
    }

    protected function makeUser(string $role): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'is_blocked' => false,
            'otp_enabled' => false,
        ]);
        $user->assignRole($role);

        return $user;
    }

    protected function actAs(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        return $this;
    }

    protected function asGuest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    protected function disk(): Filesystem
    {
        return Storage::disk((string) config('supabase-storage.disk'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function bucket(string $id, bool $public = false, array $attributes = []): Bucket
    {
        $bucket = new Bucket;
        $bucket->forceFill(array_merge([
            'id' => $id,
            'name' => $id,
            'owner_id' => (string) $this->admin->id,
            'public' => $public,
        ], $attributes))->save();

        return $bucket;
    }

    /**
     * Bucket owned by the admin and open to member uploads: every signed-in
     * account sees it and writes into it.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function openBucket(string $id, bool $public = false, array $attributes = []): Bucket
    {
        return $this->bucket($id, $public, array_merge(['allow_member_uploads' => true], $attributes));
    }

    /**
     * Raw-body upload (what supabase-js sends for a string / ArrayBuffer).
     *
     * @param  array<string, string>  $headers
     */
    protected function rawUpload(string $bucket, string $path, string $content, string $contentType = 'application/octet-stream', array $headers = [], string $method = 'POST'): TestResponse
    {
        return $this->call($method, "/storage/v1/object/{$bucket}/{$path}", [], [], [], $this->server(array_merge([
            'Content-Type' => $contentType,
            'Accept' => 'application/json',
        ], $headers)), $content);
    }

    /**
     * Multipart upload (FormData with a `file` field).
     *
     * @param  array<string, string>  $headers
     */
    protected function multipartUpload(string $bucket, string $path, string $content, string $fileName = 'file.bin', array $headers = []): TestResponse
    {
        return $this->withHeaders(array_merge(['Accept' => 'application/json'], $headers))->post(
            "/storage/v1/object/{$bucket}/{$path}",
            ['file' => UploadedFile::fake()->createWithContent($fileName, $content), 'cacheControl' => '120'],
        );
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    protected function server(array $headers): array
    {
        $server = [];

        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = $value;
        }

        return $server;
    }

    protected function png(int $width = 40, int $height = 20): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }
}
