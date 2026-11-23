<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\PlatformApiKey;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Projects\ProjectsTestCase;

class PlatformKeyCommandsTest extends ProjectsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->installPlatform();
    }

    public function test_create_shows_the_key_once_and_list_shows_only_the_prefix(): void
    {
        Artisan::call('platform:key:create', ['name' => 'ci', '--expires' => now()->addDay()->toDateString()]);
        preg_match('/sl_plk_[A-Za-z0-9]{40}/', Artisan::output(), $m);
        $key = $m[0] ?? '';

        $this->assertNotSame('', $key);

        $record = PlatformApiKey::query()->firstOrFail();
        $this->assertSame(substr($key, 0, 15), $record->prefix);
        $this->assertSame(hash('sha256', $key), $record->hash);
        $this->assertNotNull($record->expires_at);

        Artisan::call('platform:key:list');
        $list = Artisan::output();
        $this->assertStringContainsString($record->prefix, $list);
        $this->assertStringContainsString('ci', $list);
        $this->assertStringNotContainsString($key, $list);
        $this->assertStringNotContainsString($record->hash, $list);
    }

    public function test_create_refuses_a_past_or_invalid_expiry(): void
    {
        $this->assertSame(1, Artisan::call('platform:key:create', ['name' => 'old', '--expires' => '2000-01-01']));
        $this->assertSame(1, Artisan::call('platform:key:create', ['name' => 'bad', '--expires' => 'not a date at all']));
        $this->assertSame(0, PlatformApiKey::query()->count());
    }

    public function test_revoke(): void
    {
        Artisan::call('platform:key:create', ['name' => 'ci']);
        $record = PlatformApiKey::query()->firstOrFail();

        $this->assertSame(0, Artisan::call('platform:key:revoke', ['prefix' => $record->prefix]));
        $this->assertNotNull($record->fresh()?->revoked_at);

        $this->assertSame(1, Artisan::call('platform:key:revoke', ['prefix' => 'sl_plk_nothing00']));
    }
}
