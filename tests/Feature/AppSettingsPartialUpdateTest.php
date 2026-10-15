<?php

namespace Tests\Feature;

use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Saving the settings form must not blank the texts it does not send.
 */
class AppSettingsPartialUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_saving_the_form_keeps_the_texts_it_does_not_send(): void
    {
        Notification::fake();
        Role::findOrCreate('admin', 'api');
        $admin = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $admin->assignRole('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $settings = app(AppSettings::class);
        $settings->accept_terms = 'Terms the users accepted.';
        $settings->site_information = 'Contact information.';
        $settings->save();

        Sanctum::actingAs($admin);

        $this->postJson('/api/settings', [
            'site_name' => 'Renamed',
            'site_active' => true,
            'site_web' => 'example.com',
        ])->assertOk();

        $fresh = app(AppSettings::class)->refresh();
        $this->assertSame('Renamed', $fresh->site_name);
        $this->assertSame('Terms the users accepted.', $fresh->accept_terms);
        $this->assertSame('Contact information.', $fresh->site_information);
    }
}
