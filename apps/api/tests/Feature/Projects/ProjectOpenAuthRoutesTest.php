<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Models\Platform\ProjectApiKey;
use App\Platform\ProjectApiKeys;
use Illuminate\Testing\TestResponse;

/**
 * With `projects.api_keys.required`, the /auth/v1 routes Supabase's gateway
 * leaves open still answer without a key: a browser or a mail client opens
 * them (verification link, OAuth and SSO redirects), a verifier fetches the
 * JWKS, a probe the health. Everything else wants the key, `settings`
 * included, and a key that is presented is verified everywhere.
 */
class ProjectOpenAuthRoutesTest extends ProjectsTestCase
{
    private const HOST = 'a.projects.test';

    private string $publishable;

    protected function setUp(): void
    {
        parent::setUp();

        $this->installPlatform();
        config(['projects.mode' => 'registry']);
        $project = $this->registerProject('a', self::HOST);
        [, $this->publishable] = app(ProjectApiKeys::class)->create($project->id, ProjectApiKey::PUBLISHABLE, 'web');

        config(['projects.api_keys.required' => true]);
    }

    public function test_the_open_routes_answer_without_a_key(): void
    {
        foreach ([
            ['GET', '/auth/v1/health'],
            ['GET', '/auth/v1/.well-known/jwks.json'],
            ['GET', '/auth/v1/verify?token=nope&type=signup'],
            ['GET', '/auth/v1/authorize?provider=nope'],
            ['GET', '/auth/v1/callback/nope'],
            ['GET', '/auth/v1/sso/callback'],
            ['POST', '/auth/v1/sso/saml/acs/00000000-0000-0000-0000-000000000000'],
        ] as [$method, $uri]) {
            $response = $this->send($method, $uri);

            $this->assertNotSame('api_key_required', $this->code($response), "{$method} {$uri} wants a key");
        }

        $this->send('GET', '/auth/v1/health')->assertOk();
    }

    public function test_the_other_routes_still_want_the_key(): void
    {
        foreach ([
            ['GET', '/auth/v1/settings'],
            ['POST', '/auth/v1/verify'],
            ['POST', '/auth/v1/token?grant_type=password'],
            ['POST', '/auth/v1/health'],
            ['GET', '/auth/v1/user'],
            ['GET', '/auth/v1/healthz'],
            ['GET', '/rest/v1/'],
        ] as [$method, $uri]) {
            $this->send($method, $uri)->assertUnauthorized()->assertJsonPath('code', 'api_key_required');
        }

        $this->send('GET', '/auth/v1/settings', ['apikey' => $this->publishable])->assertOk();
    }

    public function test_a_wrong_key_is_refused_on_the_open_routes_too(): void
    {
        $this->send('GET', '/auth/v1/health', ['apikey' => substr($this->publishable, 0, -1).'_'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'invalid_api_key');
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function send(string $method, string $uri, array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->atHost(self::HOST)->json($method, $uri, [], $headers);
    }

    private function code(TestResponse $response): ?string
    {
        $body = json_decode((string) $response->getContent(), true);

        return is_array($body) && is_string($body['code'] ?? null) ? $body['code'] : null;
    }
}
