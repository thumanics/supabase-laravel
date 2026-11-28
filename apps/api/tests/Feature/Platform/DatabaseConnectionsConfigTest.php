<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use PDO;
use Tests\TestCase;

/**
 * The connections of config/database.php with and without a pooler
 * (DB_DIRECT_*, DB_POOLER): by default nothing changes.
 */
class DatabaseConnectionsConfigTest extends TestCase
{
    private const VARIABLES = ['DB_HOST', 'DB_PORT', 'DB_DIRECT_HOST', 'DB_DIRECT_PORT', 'DB_POOLER', 'PLATFORM_DB_HOST', 'PLATFORM_DB_PORT', 'PLATFORM_ADMIN_DB_HOST', 'REALTIME_CONNECTION'];

    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::VARIABLES as $name) {
            $this->saved[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => [$env, $server]) {
            $env === null ? $this->unsetVariable($_ENV, $name) : $_ENV[$name] = $env;
            $server === null ? $this->unsetVariable($_SERVER, $name) : $_SERVER[$name] = $server;
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $bag
     */
    private function unsetVariable(array &$bag, string $name): void
    {
        unset($bag[$name]);
    }

    /**
     * @param  array<string, string>  $env
     * @return array<string, mixed>
     */
    private function load(string $file, array $env): array
    {
        foreach ($env as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        /** @var array<string, mixed> $config */
        $config = require config_path($file.'.php');

        return $config;
    }

    public function test_without_a_pooler_the_direct_connection_is_the_default_one(): void
    {
        $config = $this->load('database', ['DB_HOST' => 'db', 'DB_PORT' => '5432']);

        $this->assertSame('db', $config['connections']['pgsql_direct']['host']);
        $this->assertSame('5432', $config['connections']['pgsql_direct']['port']);
        $this->assertSame('db', $config['connections']['platform']['host']);
        $this->assertSame([], $config['connections']['pgsql']['options']);
        $this->assertNull($this->load('realtime', [])['connection']);
    }

    public function test_behind_a_pooler_the_session_features_go_direct(): void
    {
        $config = $this->load('database', ['DB_HOST' => 'pgbouncer', 'DB_PORT' => '6432', 'DB_DIRECT_HOST' => 'db', 'DB_POOLER' => 'true']);
        $connections = $config['connections'];

        $this->assertSame('pgbouncer', $connections['pgsql']['host']);
        $this->assertSame('6432', $connections['pgsql']['port']);
        $this->assertSame([PDO::ATTR_EMULATE_PREPARES => true], $connections['pgsql']['options']);

        $this->assertSame('db', $connections['pgsql_direct']['host']);
        $this->assertSame('5432', $connections['pgsql_direct']['port']);
        $this->assertArrayNotHasKey('options', $connections['pgsql_direct']);

        $this->assertSame('db', $connections['platform']['host']);
        $this->assertSame('5432', $connections['platform']['port']);
        $this->assertSame('db', $connections['platform_admin']['host']);

        $this->assertSame('pgsql_direct', $this->load('realtime', ['DB_DIRECT_HOST' => 'db'])['connection']);
    }

    public function test_explicit_values_win(): void
    {
        $config = $this->load('database', ['DB_HOST' => 'pgbouncer', 'DB_DIRECT_HOST' => 'db', 'DB_DIRECT_PORT' => '5440', 'PLATFORM_DB_HOST' => 'registry']);

        $this->assertSame('5440', $config['connections']['pgsql_direct']['port']);
        $this->assertSame('registry', $config['connections']['platform']['host']);
        $this->assertSame('5440', $config['connections']['platform']['port']);
        $this->assertSame('custom', $this->load('realtime', ['DB_DIRECT_HOST' => 'db', 'REALTIME_CONNECTION' => 'custom'])['connection']);
    }
}
