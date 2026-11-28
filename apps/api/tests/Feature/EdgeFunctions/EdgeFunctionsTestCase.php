<?php

declare(strict_types=1);

namespace Tests\Feature\EdgeFunctions;

use App\Models\EdgeFunction;
use App\Services\EdgeFunctions\EdgeFunctionStore;
use Illuminate\Support\Facades\File;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Edge functions with a runtime that is never reached (Http::fake) and a
 * functions directory of its own, removed after each test.
 */
abstract class EdgeFunctionsTestCase extends AuthTestCase
{
    protected const UPSTREAM = 'http://edge-runtime.test:9000';

    protected const SECRET = 'relay-secret-for-tests-0123456789'; // gitleaks:allow (test value)

    protected string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sl-edge-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->directory);

        config([
            'functions.upstream' => self::UPSTREAM,
            'functions.path' => $this->directory,
            'functions.relay_secret' => self::SECRET,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    /**
     * A function as a deployment leaves it (row only, no file).
     */
    protected function function(string $slug, bool $verifyJwt = true, string $status = EdgeFunction::ACTIVE): EdgeFunction
    {
        $files = ['index.ts' => 'Deno.serve(() => new Response("ok"));'];

        return EdgeFunction::query()->create([
            'slug' => $slug,
            'name' => $slug,
            'verify_jwt' => $verifyJwt,
            'entrypoint' => 'index.ts',
            'version' => 1,
            'status' => $status,
            'checksum' => EdgeFunctionStore::checksum($files),
            'files' => array_keys($files),
            'size' => 36,
        ]);
    }
}
