<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The CAPTCHA of the public forms (auth.captcha): the proof of work of the
 * platform, Turnstile and hCaptcha, the routes it guards and the ones it
 * leaves alone, and the studio switch.
 */
class CaptchaTest extends AuthTestCase
{
    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    /**
     * @param  array<string, mixed>  $config
     */
    private function enable(string $provider = 'pow', array $config = []): void
    {
        config([
            'supabase-auth.captcha.enabled' => true,
            'supabase-auth.captcha.provider' => $provider,
            'supabase-auth.captcha.pow.maxnumber' => 300,
            ...$config,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $challenge
     */
    private function solve(?array $challenge = null, ?int $number = null): string
    {
        $challenge ??= $this->getJson('/auth/v1/captcha/challenge')->assertOk()->json();

        if ($number === null) {
            for ($number = 0; $number <= $challenge['maxnumber']; $number++) {
                if (hash('sha256', $challenge['salt'].$number) === $challenge['challenge']) {
                    break;
                }
            }
        }

        return base64_encode((string) json_encode($challenge + ['number' => $number]));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function protectedRoutes(): array
    {
        return [
            'login' => ['POST', '/api/login', ['email' => 'a@example.com', 'password' => 'x']],
            'admin login' => ['POST', '/api/admin/login', ['email' => 'a@example.com', 'password' => 'x']],
            'register' => ['POST', '/api/register', ['email' => 'a@example.com']],
            'forgot password' => ['POST', '/api/forgot-password', ['email' => 'a@example.com']],
            'resend verification' => ['POST', '/api/email/verification-resend', ['email' => 'a@example.com']],
            'token password grant' => ['POST', '/auth/v1/token?grant_type=password', ['email' => 'a@example.com', 'password' => 'x']],
            'token default grant' => ['POST', '/auth/v1/token', ['email' => 'a@example.com', 'password' => 'x']],
            'magic link' => ['POST', '/auth/v1/magiclink', ['email' => 'a@example.com']],
            'sms code' => ['POST', '/auth/v1/otp', ['phone' => '+33612345678']],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function openRoutes(): array
    {
        return [
            'refresh' => ['POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => 'nope']],
            'verify' => ['POST', '/auth/v1/verify', ['type' => 'magiclink', 'token' => 'nope', 'email' => 'a@example.com']],
            'sms verify' => ['POST', '/auth/v1/otp/verify', ['phone' => '+33612345678', 'token' => '123456']],
            'reset password' => ['POST', '/api/reset-password', ['email' => 'a@example.com', 'token' => 'x', 'password' => 'x', 'password_confirmation' => 'x']],
            'settings' => ['GET', '/api/settings', []],
            'authenticate' => ['GET', '/api/authenticate', []],
            'logout' => ['POST', '/api/logout', []],
            'mfa verify' => ['POST', '/auth/v1/factors/00000000-0000-0000-0000-000000000000/verify', []],
        ];
    }

    private function code(TestResponse $response): ?string
    {
        $code = $response->json('code');

        return is_string($code) ? $code : null;
    }

    public function test_the_challenge_is_only_issued_while_the_proof_of_work_is_on(): void
    {
        $this->getJson('/auth/v1/captcha/challenge')->assertNotFound()->assertJsonPath('code', 'captcha_disabled');

        $this->enable('turnstile');
        $this->getJson('/auth/v1/captcha/challenge')->assertNotFound();

        $this->enable();
        $body = $this->getJson('/auth/v1/captcha/challenge')->assertOk()->json();

        $this->assertSame(['algorithm', 'challenge', 'maxnumber', 'salt', 'signature'], collect($body)->keys()->sort()->values()->all());
        $this->assertSame('SHA-256', $body['algorithm']);
        $this->assertSame(300, $body['maxnumber']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{24}\?expires=\d+&$/', $body['salt']);
        $this->assertGreaterThan(time(), (int) substr($body['salt'], strpos($body['salt'], '=') + 1));
    }

    public function test_a_solved_challenge_passes_and_is_single_use(): void
    {
        $this->enable();
        $token = $this->solve();
        $payload = ['email' => 'nobody@example.com'];

        $this->postJson('/auth/v1/magiclink', $payload, ['X-Captcha-Token' => $token])->assertOk();

        $replay = $this->postJson('/auth/v1/magiclink', $payload, ['X-Captcha-Token' => $token]);
        $replay->assertStatus(422)->assertJsonPath('code', 'captcha_invalid');
    }

    public function test_the_token_may_travel_in_the_body(): void
    {
        $this->enable();

        $this->postJson('/auth/v1/magiclink', ['email' => 'nobody@example.com', 'captcha_token' => $this->solve()])->assertOk();
    }

    public function test_a_wrong_number_is_refused_and_does_not_spend_the_challenge(): void
    {
        $this->enable();
        $challenge = $this->getJson('/auth/v1/captcha/challenge')->json();
        $good = $this->solve($challenge);
        $number = json_decode((string) base64_decode($good), true)['number'];

        $bad = $this->solve($challenge, $number + 1);
        $this->postJson('/auth/v1/magiclink', ['email' => 'm1@example.com'], ['X-Captcha-Token' => $bad])
            ->assertStatus(422)->assertJsonPath('code', 'captcha_invalid');

        $this->postJson('/auth/v1/magiclink', ['email' => 'm2@example.com'], ['X-Captcha-Token' => $good])->assertOk();
    }

    public function test_a_tampered_signature_or_challenge_is_refused(): void
    {
        $this->enable();
        $challenge = $this->getJson('/auth/v1/captcha/challenge')->json();

        $forged = $challenge;
        $forged['signature'] = str_repeat('0', 64);

        // An easy challenge of the attacker's own: hash is right, the signature is not ours.
        $own = ['algorithm' => 'SHA-256', 'salt' => 'abc?expires='.(time() + 300).'&', 'maxnumber' => 1];
        $own['challenge'] = hash('sha256', $own['salt'].'0');
        $own['signature'] = $challenge['signature'];

        // The expiry of the salt cannot be pushed back: the hash covers it.
        $pushed = $challenge;
        $pushed['salt'] = preg_replace('/\d+$/', (string) (time() + 99999), $challenge['salt']);

        foreach ([$forged, $own, $pushed] as $attempt) {
            $this->postJson('/auth/v1/magiclink', ['email' => 'm3@example.com'], ['X-Captcha-Token' => $this->solve($attempt, 0)])
                ->assertStatus(422)->assertJsonPath('code', 'captcha_invalid');
        }

        $this->postJson('/auth/v1/magiclink', ['email' => 'm4@example.com'], ['X-Captcha-Token' => 'not base64 {'])
            ->assertStatus(422)->assertJsonPath('code', 'captcha_invalid');
    }

    public function test_digits_moved_from_the_number_to_the_expiry_are_refused(): void
    {
        $this->enable();
        $challenge = $this->getJson('/auth/v1/captcha/challenge')->assertOk()->json();
        $genuine = json_decode((string) base64_decode($this->solve($challenge)), true);

        // Same hash, expiry pushed far ahead: salt "…?expires=N" + "7" and the
        // number without its first digit (or the closing `&` dropped).
        $forged = $genuine;
        $digits = (string) $genuine['number'];
        $forged['salt'] = rtrim($genuine['salt'], '&').'&'.substr($digits, 0, 1);
        $forged['number'] = (int) (substr($digits, 1) === '' ? 0 : substr($digits, 1));
        $withoutClose = $genuine;
        $withoutClose['salt'] = rtrim($genuine['salt'], '&');

        foreach ([$forged, $withoutClose] as $payload) {
            $this->postJson('/api/forgot-password', ['email' => 'nobody@example.com'], ['X-Captcha-Token' => base64_encode((string) json_encode($payload))])
                ->assertStatus(422)
                ->assertJsonPath('code', 'captcha_invalid');
        }
    }

    public function test_an_expired_challenge_is_refused(): void
    {
        $this->enable();
        $token = $this->solve();

        $this->travel(301)->seconds();

        $this->postJson('/auth/v1/magiclink', ['email' => 'm5@example.com'], ['X-Captcha-Token' => $token])
            ->assertStatus(422)->assertJsonPath('code', 'captcha_invalid');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('protectedRoutes')]
    public function test_each_public_form_asks_for_a_token_when_enabled_and_not_when_disabled(string $method, string $uri, array $payload): void
    {
        $this->assertNotSame('captcha_required', $this->code($this->json($method, $uri, $payload)));

        $this->enable();
        Cache::flush();
        $this->json($method, $uri, $payload)
            ->assertStatus(422)
            ->assertJsonPath('code', 'captcha_required');

        $this->json($method, $uri, $payload, ['X-Captcha-Token' => 'garbage'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'captcha_invalid');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('openRoutes')]
    public function test_the_other_routes_never_ask_for_a_token(string $method, string $uri, array $payload): void
    {
        $this->enable();

        $this->assertNotContains($this->code($this->json($method, $uri, $payload)), ['captcha_required', 'captcha_invalid', 'captcha_unavailable']);
    }

    public function test_the_refusal_is_translated(): void
    {
        $this->enable();

        $this->postJson('/auth/v1/magiclink', ['email' => 'a@example.com'], ['Accept-Language' => 'fr'])
            ->assertJsonPath('message', 'Veuillez effectuer la vérification.');
        $this->postJson('/auth/v1/magiclink', ['email' => 'a@example.com'], ['Accept-Language' => 'pt'])
            ->assertJsonPath('message', 'Conclua a verificação.');
        $this->postJson('/auth/v1/magiclink', ['email' => 'a@example.com'], ['Accept-Language' => 'en'])
            ->assertJsonPath('message', 'Please complete the verification.');
    }

    public function test_turnstile_is_verified_with_its_siteverify_endpoint(): void
    {
        $this->enable('turnstile', ['supabase-auth.captcha.secret' => 's3cret', 'supabase-auth.captcha.site_key' => 'site']);
        Http::fake(['challenges.cloudflare.com/*' => Http::sequence()
            ->push(['success' => true])
            ->push(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->postJson('/auth/v1/magiclink', ['email' => 'm6@example.com'], ['X-Captcha-Token' => 'good'])->assertOk();
        $this->postJson('/auth/v1/magiclink', ['email' => 'm7@example.com'], ['X-Captcha-Token' => 'bad'])
            ->assertStatus(422)->assertJsonPath('code', 'captcha_invalid');

        Http::assertSent(fn ($request) => $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            && $request['secret'] === 's3cret' && $request['response'] === 'good');
    }

    public function test_hcaptcha_is_verified_with_its_siteverify_endpoint(): void
    {
        $this->enable('hcaptcha', ['supabase-auth.captcha.secret' => 's3cret', 'supabase-auth.captcha.site_key' => 'site']);
        Http::fake(['api.hcaptcha.com/*' => Http::sequence()->push(['success' => true])->push(['success' => false])]);

        $this->postJson('/auth/v1/magiclink', ['email' => 'm8@example.com'], ['X-Captcha-Token' => 'good'])->assertOk();
        $this->postJson('/auth/v1/magiclink', ['email' => 'm9@example.com'], ['X-Captcha-Token' => 'bad'])
            ->assertStatus(422)->assertJsonPath('code', 'captcha_invalid');

        Http::assertSent(fn ($request) => $request->url() === 'https://api.hcaptcha.com/siteverify' && $request['sitekey'] === 'site');
    }

    public function test_a_provider_outage_fails_closed_unless_configured_otherwise(): void
    {
        $this->enable('turnstile', ['supabase-auth.captcha.secret' => 's3cret', 'supabase-auth.captcha.site_key' => 'site']);

        Http::fake(fn () => throw new ConnectionException('timeout'));
        $this->postJson('/auth/v1/magiclink', ['email' => 'm10@example.com'], ['X-Captcha-Token' => 'x'])
            ->assertStatus(503)->assertJsonPath('code', 'captcha_unavailable');

        Http::fake(['*' => Http::response('oops', 500)]);
        $this->postJson('/auth/v1/magiclink', ['email' => 'm11@example.com'], ['X-Captcha-Token' => 'x'])
            ->assertStatus(503)->assertJsonPath('code', 'captcha_unavailable');

        Http::fake(['*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-secret']])]);
        $this->postJson('/auth/v1/magiclink', ['email' => 'm12@example.com'], ['X-Captcha-Token' => 'x'])
            ->assertStatus(503);

        config(['supabase-auth.captcha.secret' => '']);
        $this->postJson('/auth/v1/magiclink', ['email' => 'm13@example.com'], ['X-Captcha-Token' => 'x'])->assertStatus(503);

        config(['supabase-auth.captcha.fail_open' => true]);
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $this->postJson('/auth/v1/magiclink', ['email' => 'm14@example.com'], ['X-Captcha-Token' => 'x'])->assertOk();
    }

    public function test_the_public_settings_expose_the_captcha_without_its_secret(): void
    {
        $off = $this->getJson('/api/settings')->assertOk()->assertJsonPath('captcha', ['enabled' => false, 'provider' => 'pow', 'site_key' => null])->getContent();
        $this->assertIsString($off);

        $this->enable('turnstile', ['supabase-auth.captcha.secret' => 'the-secret-value', 'supabase-auth.captcha.site_key' => 'public-site-key']);
        $response = $this->getJson('/api/settings')->assertOk()
            ->assertJsonPath('captcha', ['enabled' => true, 'provider' => 'turnstile', 'site_key' => 'public-site-key']);
        $this->assertStringNotContainsString('the-secret-value', (string) $response->getContent());

        // The proof of work has no key to show.
        $this->enable('pow', ['supabase-auth.captcha.site_key' => 'public-site-key']);
        $this->getJson('/api/settings')->assertJsonPath('captcha.site_key', null);
    }

    public function test_the_studio_switches_the_captcha_and_refuses_a_provider_without_keys(): void
    {
        $this->device = $this->browserLogin($this->makeUser('admin'));
        $put = fn (array $values) => $this->send($this->device, 'PUT', '/auth/v1/admin/settings', $values);

        $put(['captcha_enabled' => true])->assertOk()->assertJsonPath('data.captcha_enabled', true)->assertJsonPath('data.captcha_provider', 'pow');
        $this->assertTrue((bool) config('supabase-auth.captcha.enabled'));

        $put(['captcha_provider' => 'bogus'])->assertStatus(422)->assertJsonValidationErrors('captcha_provider');
        $put(['captcha_provider' => 'turnstile'])->assertStatus(422)->assertJsonValidationErrors('captcha_provider');
        $put(['captcha_provider' => 'hcaptcha'])->assertStatus(422)->assertJsonValidationErrors('captcha_provider');

        config(['supabase-auth.captcha.site_key' => 'site', 'supabase-auth.captcha.secret' => 'secret']);
        $response = $put(['captcha_provider' => 'turnstile'])->assertOk()->assertJsonPath('data.captcha_provider', 'turnstile');
        $this->assertStringNotContainsString('"secret"', (string) $response->getContent());
        $response->assertJsonPath('meta.captcha.providers.1', ['name' => 'turnstile', 'configured' => true]);

        $this->getJson('/api/settings')->assertJsonPath('captcha', ['enabled' => true, 'provider' => 'turnstile', 'site_key' => 'site']);

        $put(['captcha_provider' => 'pow', 'captcha_enabled' => false])->assertOk();
        $this->getJson('/api/settings')->assertJsonPath('captcha.enabled', false);
    }

    public function test_switching_a_keyless_provider_on_is_refused(): void
    {
        $this->device = $this->browserLogin($this->makeUser('admin'));
        $put = fn (array $values) => $this->send($this->device, 'PUT', '/auth/v1/admin/settings', $values);

        // Stored first with keys present, then the keys are gone from the environment.
        config(['supabase-auth.captcha.site_key' => 'site', 'supabase-auth.captcha.secret' => 'secret']);
        $put(['captcha_provider' => 'hcaptcha'])->assertOk();
        config(['supabase-auth.captcha.site_key' => null, 'supabase-auth.captcha.secret' => null]);

        $put(['captcha_enabled' => true])->assertStatus(422)->assertJsonValidationErrors('captcha_enabled');
        $put(['captcha_enabled' => false])->assertOk();
    }
}
