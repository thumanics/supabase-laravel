<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The site logo of Settings › Administration: uploaded with the form, kept by
 * the media library on the default disk, and answered by /api/settings as a
 * URL of that file (not the URL wrapped in a path of another disk).
 */
class AppSettingsLogoTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');

        Role::findOrCreate('admin', 'api');
        $admin = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $admin->assignRole('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Sanctum::actingAs($admin);
    }

    public function test_an_uploaded_logo_is_answered_as_the_url_of_its_file(): void
    {
        $this->post('/api/settings', $this->form(UploadedFile::fake()->createWithContent('brand.png', (string) base64_decode(self::PNG))), ['Accept' => 'application/json'])
            ->assertOk();

        $url = $this->getJson('/api/settings')->assertOk()->json('site_logo');

        $this->assertIsString($url);
        $this->assertStringContainsString('brand', $url);
        $this->assertStringNotContainsString('/storage/apps/http', $url);
        $this->assertCount(1, Storage::disk('s3')->allFiles());
    }

    public function test_a_second_logo_replaces_the_first_and_webp_is_accepted(): void
    {
        $this->post('/api/settings', $this->form(UploadedFile::fake()->image('first.png')), ['Accept' => 'application/json'])->assertOk();
        $this->post('/api/settings', $this->form(UploadedFile::fake()->image('second.webp')), ['Accept' => 'application/json'])->assertOk();

        $this->assertStringContainsString('second', (string) $this->getJson('/api/settings')->json('site_logo'));
        $this->assertCount(1, Storage::disk('s3')->allFiles());
    }

    public function test_a_logo_that_is_not_an_image_is_refused(): void
    {
        $this->post('/api/settings', $this->form(UploadedFile::fake()->create('brand.pdf', 10, 'application/pdf')), ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('site_logo');

        $this->assertNull(app(AppSettings::class)->refresh()->site_logo);
    }

    /**
     * @return array<string, mixed>
     */
    private function form(UploadedFile $logo): array
    {
        return ['site_name' => 'Site', 'site_active' => '1', 'site_web' => 'example.com', 'site_logo' => $logo];
    }
}
