<?php

declare(strict_types=1);

namespace Tests\Feature\EdgeFunctions;

use App\Models\EdgeFunction;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * /functions/v1/{name}: what reaches the runtime (method, path, query,
 * headers, body), what comes back (status, headers, body), and who may call
 * a function (verify_jwt).
 */
class EdgeFunctionRelayTest extends EdgeFunctionsTestCase
{
    public function test_without_a_runtime_the_endpoint_is_a_404(): void
    {
        Http::fake();
        config(['functions.upstream' => '']);
        $this->function('hello', false);

        $this->relay('POST', '/functions/v1/hello')->assertNotFound()->assertJsonPath('code', 'functions_disabled')->assertHeader('x-relay-error', 'true');
        Http::assertNothingSent();
    }

    public function test_an_unknown_reserved_or_inactive_function_is_a_404(): void
    {
        Http::fake();
        $this->function('paused', false, EdgeFunction::INACTIVE);

        foreach (['/functions/v1/nope', '/functions/v1/main', '/functions/v1/paused', '/functions/v1/_shared'] as $uri) {
            $this->relay('POST', $uri)->assertNotFound()->assertJsonPath('code', 'function_not_found');
        }
        Http::assertNothingSent();
    }

    public function test_a_function_that_verifies_the_jwt_refuses_an_anonymous_caller(): void
    {
        Http::fake(['*' => Http::response('', 204)]);
        $this->function('secure');

        $this->relay('POST', '/functions/v1/secure', '{"a":1}')->assertUnauthorized()->assertJsonPath('code', 'unauthorized');
        $this->relay('POST', '/functions/v1/secure', '{}', ['HTTP_AUTHORIZATION' => 'Bearer not-a-token'])->assertUnauthorized();
        Http::assertNothingSent();

        // The preflight is the function's own business (CORS), as on Supabase.
        $this->relay('OPTIONS', '/functions/v1/secure')->assertNoContent();
        Http::assertSentCount(1);
    }

    public function test_a_signed_in_user_reaches_a_function_that_verifies_the_jwt(): void
    {
        Http::fake(['*' => Http::response('{"hello":"world"}', 200, ['Content-Type' => 'application/json'])]);
        $this->function('secure');
        $token = $this->tokenLogin($this->makeUser())['token'];

        $response = $this->relay('POST', '/functions/v1/secure', '{"name":"x"}', ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json']);

        $response->assertOk();
        $this->assertSame('{"hello":"world"}', $response->streamedContent());
        Http::assertSent(fn (Request $request): bool => $request->header('authorization') === ['Bearer '.$token]
            && $request->body() === '{"name":"x"}');
    }

    public function test_a_function_without_verify_jwt_answers_anybody(): void
    {
        Http::fake(['*' => Http::response('public', 200, ['Content-Type' => 'text/plain'])]);
        $this->function('open', false);

        $response = $this->relay('GET', '/functions/v1/open');

        $response->assertOk();
        $this->assertSame('public', $response->streamedContent());
    }

    /**
     * A function answers on the origin of the API (the Studio's cookie): its
     * HTML is served as text, sandboxed and never sniffed, as Supabase does.
     */
    public function test_what_a_function_returns_never_runs_as_a_page_of_the_api(): void
    {
        $this->function('page', false);
        $type = '';
        Http::fake(['*' => function () use (&$type) {
            return Http::response('<script>alert(1)</script>', 200, ['Content-Type' => $type]);
        }]);

        foreach (['text/html; charset=utf-8', 'image/svg+xml', 'application/xhtml+xml'] as $type) {
            $response = $this->relay('GET', '/functions/v1/page');

            $response->assertOk();
            $this->assertSame('text/plain; charset=utf-8', $response->headers->get('content-type'), $type);
            $this->assertSame('nosniff', $response->headers->get('x-content-type-options'));
            $this->assertStringContainsString('sandbox', (string) $response->headers->get('content-security-policy'));
        }

        $type = 'application/json';
        $this->assertSame('application/json', $this->relay('GET', '/functions/v1/page')->headers->get('content-type'));
    }

    public function test_the_request_goes_to_the_runtime_as_it_came(): void
    {
        Http::fake(['*' => Http::response('created', 201, ['Content-Type' => 'text/plain', 'X-Answer' => '42', 'Set-Cookie' => 'stolen=1'])]);
        $function = $this->function('echo', false);

        $response = $this->relay('POST', '/functions/v1/echo/sub/path?b=2&a=1', "  raw body\n", [
            'CONTENT_TYPE' => 'text/plain',
            'HTTP_X_CUSTOM' => 'kept',
            'HTTP_COOKIE' => 'laravel_session=secret',
            'HTTP_X_SL_RELAY' => 'forged',
            'HTTP_X_SL_VERIFY_JWT' => 'true',
            'HTTP_X_XSRF_TOKEN' => 'csrf',
        ]);

        $response->assertStatus(201);
        $this->assertSame('created', $response->streamedContent());
        $this->assertSame('42', $response->headers->get('X-Answer'));
        $this->assertNull($response->headers->get('Set-Cookie'));

        Http::assertSent(function (Request $request) use ($function): bool {
            return $request->method() === 'POST'
                && $request->url() === self::UPSTREAM.'/echo/sub/path?b=2&a=1'
                && $request->body() === "  raw body\n"
                && $request->header('content-type') === ['text/plain']
                && $request->header('x-custom') === ['kept']
                && ! $request->hasHeader('cookie')
                && ! $request->hasHeader('x-xsrf-token')
                && $request->header('x-sl-relay') === [self::SECRET]
                && $request->header('x-sl-verify-jwt') === ['false']
                && $request->header('x-sl-function-dir') === ['echo']
                && $request->header('x-sl-function-version') === [$function->checksum]
                && $request->header('x-sl-entrypoint') === ['index.ts'];
        });
    }

    /**
     * A dot segment would let the runtime resolve another function than the
     * one the API checked (its verify_jwt skipped): refused, however encoded.
     */
    public function test_a_path_with_a_dot_segment_never_reaches_the_runtime(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->function('open', false);
        $this->function('secure');

        foreach ([
            '/functions/v1/open/../secure',
            '/functions/v1/open/%2e%2e/secure',
            '/functions/v1/open/%2E%2E/secure',
            '/functions/v1/open/%2e./secure',
            '/functions/v1/open/./secure',
            '/functions/v1/open/.',
            '/functions/v1/open/sub/..',
            '/functions/v1/open/%252e%252e/secure',
            '/functions/v1/open/a%2f..%2fsecure',
            '/functions/v1/open/a%5c..%5csecure',
        ] as $uri) {
            $this->relay('POST', $uri, '{}')->assertStatus(400)->assertJsonPath('code', 'invalid_path')->assertHeader('x-relay-error', 'true');
        }
        Http::assertNothingSent();

        // Dots inside a name are not segments.
        $this->relay('GET', '/functions/v1/open/files/report.v2.json/..x')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_the_function_headers_of_a_client_are_replaced_by_the_relay(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->function('open', false);

        $this->relay('POST', '/functions/v1/open', '{}', [
            'HTTP_X_SL_FUNCTION_SLUG' => 'secure',
            'HTTP_X_SL_FUNCTION_DIR' => '_projects/other/secure',
            'HTTP_X_SL_ENTRYPOINT' => '../../etc/passwd',
            'HTTP_X_SL_FUNCTION_VERSION' => 'forged',
        ])->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->header('x-sl-function-slug') === ['open']
            && $request->header('x-sl-function-dir') === ['open']
            && $request->header('x-sl-entrypoint') === ['index.ts']
            && $request->header('x-sl-function-version') !== ['forged']
            && count($request->header('x-sl-function-version')) === 1);
    }

    public function test_every_method_is_relayed_with_its_status(): void
    {
        Http::fake(['*' => fn (Request $request) => Http::response($request->method(), $request->method() === 'DELETE' ? 202 : 418)]);
        $this->function('verbs', false);

        foreach (['GET', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $response = $this->relay($method, '/functions/v1/verbs', $method === 'GET' ? null : '{}');

            $response->assertStatus($method === 'DELETE' ? 202 : 418);
            $this->assertSame($method, $response->streamedContent());
        }
    }

    public function test_the_project_key_of_supabase_js_goes_back_to_authorization(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->function('keyed', false);

        $this->relay('POST', '/functions/v1/keyed', '{}', ['HTTP_APIKEY' => 'publishable-key'])->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->header('apikey') === ['publishable-key']
            && $request->header('authorization') === ['Bearer publishable-key']);
    }

    public function test_a_multipart_body_parsed_by_php_is_sent_again_as_parts(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->function('upload', false);

        $this->app['auth']->forgetGuards();
        $response = $this->call('POST', '/functions/v1/upload', ['title' => 'Report'], [], [
            'document' => UploadedFile::fake()->createWithContent('report.txt', 'file content'),
        ], ['CONTENT_TYPE' => 'multipart/form-data; boundary=----client', 'HTTP_ACCEPT' => '*/*']);

        $response->assertOk();
        Http::assertSent(function (Request $request): bool {
            $type = (string) ($request->header('content-type')[0] ?? '');

            return str_starts_with($type, 'multipart/form-data; boundary=')
                && ! str_contains($type, '----client')
                && str_contains($request->body(), 'name="title"')
                && str_contains($request->body(), 'Report')
                && str_contains($request->body(), 'filename="report.txt"')
                && str_contains($request->body(), 'file content');
        });
    }

    public function test_a_runtime_that_cannot_be_reached_is_a_502(): void
    {
        Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect')]);
        $this->function('down', false);

        $this->relay('POST', '/functions/v1/down', '{}')->assertStatus(502)->assertJsonPath('code', 'functions_unreachable')->assertHeader('x-relay-error', 'true');
    }

    /**
     * One request with a raw body, no session.
     *
     * @param  array<string, string>  $server
     */
    private function relay(string $method, string $uri, ?string $body = null, array $server = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->call($method, $uri, [], [], [], $server + ['HTTP_ACCEPT' => '*/*'], $body);
    }
}
