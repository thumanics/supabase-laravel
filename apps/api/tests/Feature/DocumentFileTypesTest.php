<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The document upload accepts what the front's file picker offers
 * (environment.extensions_files): text, CSV and slides were refused by the
 * API (422) while images were refused by the front.
 */
class DocumentFileTypesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Storage::fake('s3');
        config(['filesystems.default' => 's3']);

        Role::findOrCreate('admin', 'api');
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $user->assignRole('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Sanctum::actingAs($user);
    }

    public function test_the_types_the_front_offers_are_accepted(): void
    {
        $files = [
            UploadedFile::fake()->createWithContent('notes.txt', "plain text\n"),
            UploadedFile::fake()->createWithContent('table.csv', "a,b\n1,2\n"),
            UploadedFile::fake()->image('photo.png'),
            UploadedFile::fake()->image('photo.jpg'),
        ];

        foreach ($files as $file) {
            $this->post('/api/documents', ['name' => 'dir_test', 'description' => 'd', 'files' => [$file]], ['Accept' => 'application/json'])
                ->assertSuccessful();
        }
    }

    public function test_an_executable_is_refused(): void
    {
        $this->post('/api/documents', ['name' => 'dir_test', 'description' => 'd', 'files' => [UploadedFile::fake()->create('tool.exe', 4, 'application/x-msdownload')]], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('files.0');
    }
}
