<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * OAuth sign-in (/auth/v1/authorize, /auth/v1/callback/{provider}): the
 * callback only accepts a `state` this API issued, once (login CSRF).
 */
class ExternalProviderStateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'supabase-auth.external.providers' => ['github'],
            'services.github' => ['client_id' => 'id', 'client_secret' => 'secret', 'redirect' => 'https://app.test/auth/v1/callback/github'],
        ]);
        $this->app->bind('supabase-auth.external.resolver', fn () => fn () => response()->json(['ok' => true]));
    }

    public function test_authorize_issues_a_state_and_sends_it_to_the_provider(): void
    {
        $response = $this->getJson('/auth/v1/authorize?provider=github')->assertOk();
        $url = (string) $response->json('url');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertNotEmpty($query['state'] ?? null);
        $this->assertSame('github', Cache::get('supabase-auth:oauth-state:'.$query['state']));
        $response->assertCookie('oauth_state', $query['state'], false);
    }

    public function test_the_callback_refuses_a_missing_an_unknown_or_a_replayed_state(): void
    {
        $this->getJson('/auth/v1/callback/github?code=abc')->assertStatus(400)->assertSee('invalid_state');
        $this->getJson('/auth/v1/callback/github?code=abc&state=forged')->assertStatus(400);

        // A valid state opened in another browser (no cookie, or another one) is refused
        // and stays usable by the browser that started the sign-in.
        Cache::put('supabase-auth:oauth-state:known', 'github', 600);
        $this->getJson('/auth/v1/callback/github?code=abc&state=known')->assertStatus(400);
        $this->withCredentials()->withUnencryptedCookie('oauth_state', 'other')->getJson('/auth/v1/callback/github?code=abc&state=known')->assertStatus(400);
        $this->assertSame('github', Cache::get('supabase-auth:oauth-state:known'));

        // A state issued for another provider is refused too, and is spent by the attempt.
        Cache::put('supabase-auth:oauth-state:foreign', 'google', 600);
        $this->withCredentials()->withUnencryptedCookie('oauth_state', 'foreign')->getJson('/auth/v1/callback/github?code=abc&state=foreign')->assertStatus(400);
        $this->assertNull(Cache::get('supabase-auth:oauth-state:foreign'));
    }
}
