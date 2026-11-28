<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PDOException;
use Tests\TestCase;

/**
 * A database failure never reaches a client with its text (the SQL, the
 * values, the host and the port of the database), even with APP_DEBUG on:
 * the client reads a generic message, the logs keep the detail.
 */
class ServerErrorsAreGenericTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('api')->get('/api/_test/query-failure', fn () => DB::select('select no_such_column from users'));
        Route::middleware('api')->get('/api/_test/pdo-failure', fn () => throw new PDOException('SQLSTATE[08006] could not connect to server: Host 10.0.0.5 port 5433'));
    }

    public function test_a_query_failure_answers_the_generic_message_even_in_debug(): void
    {
        config(['app.debug' => true]);

        $response = $this->getJson('/api/_test/query-failure');

        $response->assertStatus(500)->assertExactJson(['message' => __('errors.server')]);
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertStringNotContainsString('no_such_column', $response->getContent());
        $this->assertStringNotContainsString('Host', $response->getContent());
    }

    public function test_a_connection_failure_answers_the_generic_message_too(): void
    {
        config(['app.debug' => true]);

        $response = $this->getJson('/api/_test/pdo-failure');

        $response->assertStatus(500)->assertExactJson(['message' => __('errors.server')]);
        $this->assertStringNotContainsString('5433', $response->getContent());
    }

    public function test_the_message_follows_the_language_of_the_request(): void
    {
        $this->getJson('/api/_test/query-failure', ['Accept-Language' => 'fr'])
            ->assertStatus(500)
            ->assertExactJson(['message' => trans('errors.server', [], 'fr')]);
    }
}
