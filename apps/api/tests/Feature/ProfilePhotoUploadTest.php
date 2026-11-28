<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The profile photo sent as a file (multipart, the Settings › Profile form):
 * the API keeps it on the default disk under `temporaryDirectory/`, the
 * ProcessUserFiles job (sync queue here) moves it into the media library
 * from that same disk, and the account answers a URL for it.
 */
class ProfilePhotoUploadTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.default' => 's3']);
        Storage::fake('s3');
        Storage::fake('profils');
        Role::findOrCreate('user', 'api');
    }

    public function test_an_uploaded_photo_reaches_the_media_library_and_the_account(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        Sanctum::actingAs($user);

        $this->post('/api/users/'.$user->slug, [
            '_method' => 'PUT',
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'photo' => UploadedFile::fake()->createWithContent('avatar.png', (string) base64_decode(self::PNG)),
        ], ['Accept' => 'application/json'])->assertOk();

        $user->refresh();
        $media = $user->getFirstMedia('profils');

        $this->assertNotNull($media, 'the job found the file it was given');
        $this->assertStringStartsWith('avatar_', $media->file_name);
        $this->assertNotNull($user->photo);
        // The temporary copy is gone once the job is done.
        $this->assertSame([], Storage::disk('s3')->allFiles('temporaryDirectory'));

        $this->getJson('/api/users/'.$user->slug)
            ->assertOk()
            ->assertJsonPath('data.photo', fn ($url) => is_string($url) && $url !== '');
    }

    public function test_a_file_left_by_an_earlier_failed_upload_never_replaces_the_new_photo(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        Sanctum::actingAs($user);
        // What a failed upload left behind (sorted after the new file).
        Storage::disk('s3')->put("temporaryDirectory/profils/{$user->id}/zz-old_1.png", (string) base64_decode(self::PNG));

        $this->post('/api/users/'.$user->slug, [
            '_method' => 'PUT',
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'photo' => UploadedFile::fake()->createWithContent('new.png', (string) base64_decode(self::PNG)),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertStringStartsWith('new_', $user->refresh()->getFirstMedia('profils')->file_name);
        $this->assertSame([], Storage::disk('s3')->allFiles('temporaryDirectory'));
    }

    public function test_a_webp_photo_is_accepted_and_a_pdf_refused(): void
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        Sanctum::actingAs($user);

        $body = fn (UploadedFile $photo) => [
            '_method' => 'PUT',
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'photo' => $photo,
        ];

        $this->post('/api/users/'.$user->slug, $body(UploadedFile::fake()->create('note.pdf', 10, 'application/pdf')), ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('photo');

        $this->post('/api/users/'.$user->slug, $body(UploadedFile::fake()->image('avatar.webp')), ['Accept' => 'application/json'])
            ->assertOk();
    }
}
