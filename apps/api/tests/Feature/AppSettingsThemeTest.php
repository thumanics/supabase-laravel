<?php

namespace Tests\Feature;

use App\Http\Requests\AppSettingsRequest;
use App\Settings\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * The colour theme of the web application is a public setting: the guest
 * pages apply it too. Only the themes the web application declares pass.
 */
class AppSettingsThemeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_public_settings_carry_the_apple_theme_by_default(): void
    {
        $this->getJson('/api/settings')->assertOk()->assertJsonPath('site_theme', 'apple');
    }

    public function test_the_public_settings_carry_the_saved_theme(): void
    {
        $settings = app(AppSettings::class);
        $settings->site_theme = 'teal';
        $settings->save();

        $this->getJson('/api/settings')->assertOk()->assertJsonPath('site_theme', 'teal');
    }

    public function test_only_a_declared_theme_is_accepted(): void
    {
        $rules = ['site_theme' => (new AppSettingsRequest)->rules()['site_theme']];

        $this->assertTrue(Validator::make(['site_theme' => 'green'], $rules)->passes());
        $this->assertTrue(Validator::make([], $rules)->passes());
        $this->assertFalse(Validator::make(['site_theme' => 'neon'], $rules)->passes());
    }
}
