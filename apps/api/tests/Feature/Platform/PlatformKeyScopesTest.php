<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Platform\PlatformApiKey;
use App\Platform\PlatformApiKeys;
use App\Platform\PlatformKeyScopes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

class PlatformKeyScopesTest extends PlatformApiTestCase
{
    private string $a = '';

    private string $b = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = str_repeat('a', 20);
        $this->b = str_repeat('b', 20);
    }

    /**
     * @param  list<string>  $scopes
     * @param  list<string>  $refs
     */
    private function keyWith(array $scopes, array $refs = []): string
    {
        return $this->app->make(PlatformApiKeys::class)->create('scoped', null, $scopes, $refs)[1];
    }

    public function test_a_full_key_keeps_its_power_and_a_read_key_cannot_write(): void
    {
        $this->registerProject('a', 'a.projects.test');

        $this->api('GET', '/projects')->assertOk();

        $read = $this->keyWith(['projects:read']);
        $this->api('GET', '/projects', key: $read)->assertOk();
        $this->api('POST', '/projects/'.$this->a.'/suspend', key: $read)->assertForbidden()->assertJsonPath('error', 'insufficient_scope');
        $this->api('GET', '/projects/'.$this->a.'/usage', key: $read)->assertForbidden()->assertJsonPath('required_scope', 'usage:read');
        $this->api('PUT', '/settings', key: $read)->assertForbidden();
    }

    public function test_a_write_scope_implies_the_read_of_the_same_resource_only(): void
    {
        $this->registerProject('a', 'a.projects.test');
        $key = $this->keyWith(['backups:write']);

        $this->api('GET', '/projects/'.$this->a.'/backups', key: $key)->assertOk();
        $this->api('GET', '/projects', key: $key)->assertForbidden();
    }

    public function test_the_reauth_protected_routes_need_their_own_scope(): void
    {
        $this->registerProject('a', 'a.projects.test');
        $other = $this->keyWith(['projects:read', 'backups:write']);

        $this->api('DELETE', '/projects/'.$this->a, key: $other)->assertForbidden();
        $this->api('POST', '/projects/'.$this->a.'/keys', key: $other)->assertForbidden();
        $this->api('DELETE', '/projects/'.$this->a.'/keys/1', key: $other)->assertForbidden();
        $this->api('PUT', '/settings', key: $other)->assertForbidden();
        $this->api('PUT', '/projects/'.$this->a.'/limits', key: $other)->assertForbidden();
    }

    public function test_a_key_restricted_to_projects_reaches_only_those(): void
    {
        $this->registerProject('a', 'a.projects.test');
        $this->registerProject('b', 'b.projects.test');
        $key = $this->keyWith(['projects:read'], [$this->a]);

        $this->api('GET', '/projects/'.$this->a, key: $key)->assertOk();
        $this->api('GET', '/projects/'.$this->b, key: $key)->assertForbidden();
        $this->api('GET', '/projects', key: $key)->assertForbidden();
    }

    public function test_session_only_routes_are_refused_to_every_key(): void
    {
        $this->api('POST', '/auth/logout')->assertForbidden();
        $this->api('POST', '/auth/reauth')->assertForbidden();
        $this->api('GET', '/project')->assertForbidden();
    }

    public function test_every_route_behind_the_authentication_is_mapped(): void
    {
        $sessionOnly = ['auth/logout', 'auth/reauth', 'project'];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'platform/v1/')) {
                continue;
            }

            $uri = (string) preg_replace('#^platform/v1/#', '', $route->uri());

            if (str_starts_with($uri, 'auth/') || in_array($uri, $sessionOnly, true)) {
                continue;
            }

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->assertArrayHasKey($method.' '.$uri, PlatformKeyScopes::map(), $method.' '.$uri.' is not mapped');
            }
        }
    }

    public function test_a_key_without_scopes_holds_nothing(): void
    {
        $key = $this->keyWith(['projects:read']);
        PlatformApiKey::query()->where('name', 'scoped')->update(['scopes' => null]);

        $this->assertFalse((new PlatformApiKey)->can('projects:read'));
        $this->api('GET', '/projects', key: $key)->assertForbidden();
    }

    public function test_the_create_command_takes_scopes_and_projects(): void
    {
        $this->assertSame(0, Artisan::call('platform:key:create', ['name' => 'ci', '--scope' => ['projects:read', 'usage:read'], '--project' => [str_repeat('a', 20)]]));

        $record = PlatformApiKey::query()->where('name', 'ci')->firstOrFail();
        $this->assertSame(['projects:read', 'usage:read'], $record->scopes);
        $this->assertSame([str_repeat('a', 20)], $record->project_refs);

        Artisan::call('platform:key:list');
        $this->assertStringContainsString('projects:read,usage:read', Artisan::output());

        $this->assertSame(1, Artisan::call('platform:key:create', ['name' => 'bad', '--scope' => ['nope:all']]));
        $this->assertSame(1, Artisan::call('platform:key:create', ['name' => 'bad2', '--project' => ['Not A Ref!']]));

        Artisan::call('platform:key:create', ['name' => 'full']);
        $this->assertSame(['*'], PlatformApiKey::query()->where('name', 'full')->firstOrFail()->scopes);
    }
}
