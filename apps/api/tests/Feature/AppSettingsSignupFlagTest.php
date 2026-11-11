<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The public settings tell the guest pages whether sign-ups are open, so
 * "Create an account" can be hidden when an administrator closed them.
 */
class AppSettingsSignupFlagTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_public_settings_say_the_sign_ups_are_open_by_default(): void
    {
        $this->getJson('/api/settings')->assertOk()->assertJsonPath('signup_enabled', true);
    }

    public function test_the_public_settings_say_when_the_sign_ups_are_closed(): void
    {
        config(['supabase-auth.settings.signup_enabled' => false]);

        $this->getJson('/api/settings')->assertOk()->assertJsonPath('signup_enabled', false);
    }
}
