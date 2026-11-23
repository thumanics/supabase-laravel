<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Platform\PlatformApiKeys;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Projects\ProjectsTestCase;

abstract class PlatformApiTestCase extends ProjectsTestCase
{
    protected const CONSOLE = 'console.projects.test';

    protected string $key = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->installPlatform();
        config(['projects.mode' => 'registry', 'projects.console_host' => self::CONSOLE]);

        [, $this->key] = $this->app->make(PlatformApiKeys::class)->create('tests');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function api(string $method, string $path, array $data = [], ?string $key = null, string $host = self::CONSOLE): TestResponse
    {
        return $this->atHost($host)
            ->withHeaders(['Authorization' => 'Bearer '.($key ?? $this->key)])
            ->json($method, '/platform/v1'.$path, $data);
    }
}
