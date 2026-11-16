<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Testing\TestResponse;

/**
 * What the single sign-on tests share: the feature switched on with fixed
 * public URLs, and the requests that do not come from the front end (the
 * browser returning from the identity provider carries the cookies of the
 * API but neither the Origin of the SPA nor a session).
 */
abstract class SsoTestCase extends AuthTestCase
{
    protected const API = 'https://api.example.test';

    protected const LANDING = 'http://localhost:4200/auth/sso';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'supabase-auth.sso.enabled' => true,
            'supabase-auth.sso.base_url' => self::API,
            'supabase-auth.sso.redirect' => self::LANDING,
            'supabase-auth.sso.redirect_allow_list' => [self::SPA_ORIGIN],
            'supabase-auth.sso.url.allow_private' => false,
            // No DNS from the tests: the names below do not exist.
            'supabase-auth.sso.url.resolve_dns' => false,
        ]);
    }

    /**
     * A request made by the browser of `$device` on its way back from the
     * identity provider, or by a token client that kept the cookie.
     *
     * @param  array<string, mixed>  $device
     * @param  array<string, mixed>  $data
     */
    protected function fromOutside(array $device, string $method, string $uri, array $data = [], bool $json = false): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('api');
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->withCredentials();

        if (isset($device['jar']['sso_state'])) {
            $this->withUnencryptedCookie('sso_state', $device['jar']['sso_state']);
        }

        return $json ? $this->json($method, $uri, $data) : $this->call($method, $uri, $data, $this->prepareCookiesForRequest());
    }

    /**
     * The query of the front-end URL the browser was sent back to.
     *
     * @return array<string, string>
     */
    protected function landing(TestResponse $response, string $expected = self::LANDING): array
    {
        $response->assertStatus(303);
        $location = (string) $response->headers->get('Location');

        $this->assertStringStartsWith($expected.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    /**
     * @return array<string, string>
     */
    protected function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }
}
