<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The default mode: whatever the host, the installation answers and the
 * registry is neither read nor connected.
 */
class SingleModeTest extends TestCase
{
    public function test_single_is_the_default_mode_and_the_registry_is_never_opened(): void
    {
        $this->assertSame('single', config('projects.mode'));

        $keys = ['database', 'cors', 'sanctum', 'cache.prefix', 'supabase-auth.jwt', 'filesystems.disks'];
        $before = array_map(static fn (string $key): mixed => config($key), $keys);

        $this->withServerVariables(['HTTP_HOST' => 'whatever.projects.test', 'HTTP_X_PROJECT_REF' => 'ignored'])
            ->get('/up')
            ->assertOk();

        $this->assertArrayNotHasKey('platform', DB::getConnections());
        $this->assertSame($before, array_map(static fn (string $key): mixed => config($key), $keys));
    }
}
