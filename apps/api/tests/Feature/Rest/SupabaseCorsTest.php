<?php

declare(strict_types=1);

namespace Tests\Feature\Rest;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * supabase-js from another origin: the Supabase paths answer the preflight
 * and the responses expose the headers the clients read (row count, applied
 * preferences, pagination of the users, resumable uploads), with the
 * credentials rules unchanged (an allowed origin echoed, never `*`).
 */
class SupabaseCorsTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://localhost:4200';

    public function test_the_supabase_paths_answer_the_preflight(): void
    {
        foreach (['/rest/v1/countries', '/auth/v1/token', '/storage/v1/object/b/a.txt', '/graphql/v1'] as $uri) {
            $this->call('OPTIONS', $uri, [], [], [], [
                'HTTP_ORIGIN' => self::ORIGIN,
                'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
                'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'apikey, authorization, content-type, prefer, x-client-info',
            ])
                ->assertNoContent()
                ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
                ->assertHeader('Access-Control-Allow-Credentials', 'true');
        }
    }

    public function test_the_headers_the_clients_read_are_exposed(): void
    {
        $exposed = $this->getJson('/auth/v1/health', ['Origin' => self::ORIGIN])
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
            ->headers->get('Access-Control-Expose-Headers');

        $names = array_map('trim', explode(',', (string) $exposed));

        foreach (['Content-Range', 'Preference-Applied', 'Content-Profile', 'Location', 'X-Total-Count', 'Link', 'Retry-After', 'Upload-Offset', 'Tus-Resumable', 'ETag'] as $header) {
            $this->assertContains($header, $names);
        }
    }

    public function test_an_unknown_origin_gets_no_grant(): void
    {
        $this->getJson('/auth/v1/health', ['Origin' => 'https://elsewhere.example'])
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }
}
