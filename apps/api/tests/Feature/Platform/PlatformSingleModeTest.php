<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlatformSingleModeTest extends TestCase
{
    public function test_the_platform_api_is_a_404_in_single_mode_and_never_opens_the_registry(): void
    {
        $this->assertSame('single', config('projects.mode'));
        config(['projects.console_host' => 'console.projects.test']);

        $this->withServerVariables(['HTTP_HOST' => 'console.projects.test'])
            ->withHeaders(['Authorization' => 'Bearer sl_plk_'.str_repeat('a', 40)])
            ->getJson('http://console.projects.test/platform/v1/projects')
            ->assertNotFound()
            ->assertJsonPath('error', 'not_found');

        $this->assertArrayNotHasKey('platform', DB::getConnections());
    }
}
