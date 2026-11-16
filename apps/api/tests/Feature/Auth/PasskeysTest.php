<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Models\WebAuthnCredential;

/**
 * Passkeys: an account registers one, then signs in with it. The
 * authenticator is played by this test (an ES256 key pair, the attestation
 * object and the signatures built by hand), so every answer the server
 * must refuse can be forged: another origin, a challenge already used, a
 * bad signature, a counter going back.
 */
class PasskeysTest extends AuthTestCase
{
    private const RP_ID = 'localhost';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'supabase-auth.webauthn.enabled' => true,
            'supabase-auth.webauthn.rp_id' => self::RP_ID,
            'supabase-auth.webauthn.rp_name' => 'Test application',
            'supabase-auth.webauthn.origins' => [self::SPA_ORIGIN],
        ]);
    }

    public function test_an_account_registers_a_passkey_then_signs_in_with_it(): void
    {
        $user = $this->makeUser();
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);
        $authenticator = $this->authenticator();

        $options = $this->send($device, 'POST', '/auth/v1/passkeys/options')->assertOk()->json('options');

        $this->assertSame(['id' => self::RP_ID, 'name' => 'Test application'], $options['rp']);
        $this->assertSame((string) $user->id, $this->decode($options['user']['id']));
        $this->assertSame($user->email, $options['user']['name']);
        $this->assertSame(32, strlen($this->decode($options['challenge'])));
        $this->assertSame('none', $options['attestation']);
        $this->assertSame('required', $options['authenticatorSelection']['userVerification']);
        $this->assertSame('preferred', $options['authenticatorSelection']['residentKey']);
        $this->assertContains(['type' => 'public-key', 'alg' => -7], $options['pubKeyCredParams']);

        $registered = $this->send($device, 'POST', '/auth/v1/passkeys', [
            'credential' => $this->attestation($authenticator, $options['challenge']),
            'friendly_name' => 'Laptop',
        ])->assertCreated()->assertJsonPath('friendly_name', 'Laptop')->json();

        $this->assertArrayNotHasKey('public_key', $registered);
        $this->send($device, 'GET', '/auth/v1/passkeys')->assertOk()->assertJsonCount(1, 'passkeys')->assertJsonPath('passkeys.0.id', $registered['id']);
        $this->assertDatabaseHas('auth_webauthn_credentials', ['id' => $registered['id'], 'user_id' => $user->id, 'credential_id' => $this->encode($authenticator['id'])]);
        $this->assertDatabaseHas('auth_audit_log', ['event' => 'passkey_registered', 'user_id' => $user->id]);

        // The authenticator already registered is excluded from the next registration.
        $again = $this->send($device, 'POST', '/auth/v1/passkeys/options')->assertOk()->json('options');
        $this->assertSame($this->encode($authenticator['id']), $again['excludeCredentials'][0]['id']);

        // Nobody is named: the authenticator says which account it holds a passkey for.
        $ceremony = $this->postJson('/auth/v1/passkeys/sign-in/options')->assertOk()->json();
        $this->assertSame(self::RP_ID, $ceremony['options']['rpId']);
        $this->assertSame('required', $ceremony['options']['userVerification']);
        $this->assertSame([], $ceremony['options']['allowCredentials'] ?? []);

        $this->postJson('/auth/v1/passkeys/sign-in', [
            'handle' => $ceremony['handle'],
            'credential' => $this->assertion($authenticator, $ceremony['options']['challenge'], counter: 1, userHandle: (string) $user->id),
        ])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('aal', 'aal1')
            ->assertJsonStructure(['access_token', 'refresh_token']);

        $stored = WebAuthnCredential::query()->findOrFail($registered['id']);
        $this->assertSame(1, $stored->sign_count);
        $this->assertNotNull($stored->last_used_at);
        $this->assertDatabaseHas('auth_audit_log', ['event' => 'passkey_used', 'user_id' => $user->id]);
    }

    public function test_an_email_narrows_the_sign_in_to_the_passkeys_of_that_account_and_a_browser_gets_its_cookie(): void
    {
        $user = $this->makeUser();
        $authenticator = $this->register($user);
        $browser = ['jar' => []];

        $ceremony = $this->send($browser, 'POST', '/auth/v1/passkeys/sign-in/options', ['email' => $user->email])->assertOk()->json();
        $this->assertSame([$this->encode($authenticator['id'])], array_column($ceremony['options']['allowCredentials'], 'id'));

        // An address without passkey gets a credential too, always the same one.
        $unknown = $this->postJson('/auth/v1/passkeys/sign-in/options', ['email' => 'nobody@example.test'])->assertOk()->json('options.allowCredentials');
        $this->assertCount(1, $unknown);
        $this->assertSame($unknown, $this->postJson('/auth/v1/passkeys/sign-in/options', ['email' => 'nobody@example.test'])->json('options.allowCredentials'));

        // The authenticator of a key that is not discoverable names nobody.
        $this->send($browser, 'POST', '/auth/v1/passkeys/sign-in', [
            'handle' => $ceremony['handle'],
            'credential' => $this->assertion($authenticator, $ceremony['options']['challenge'], counter: 1),
        ])->assertOk()->assertJsonPath('user.id', $user->id)->assertJsonMissingPath('access_token');

        $this->send($browser, 'GET', '/auth/v1/user')->assertOk();
    }

    public function test_an_answer_made_for_another_origin_is_refused(): void
    {
        $user = $this->makeUser();
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);
        $authenticator = $this->authenticator();

        $options = $this->send($device, 'POST', '/auth/v1/passkeys/options')->assertOk()->json('options');
        $this->send($device, 'POST', '/auth/v1/passkeys', ['credential' => $this->attestation($authenticator, $options['challenge'], origin: 'https://evil.example')])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_passkey');
        $this->assertDatabaseCount('auth_webauthn_credentials', 0);

        $authenticator = $this->register($user);

        foreach (['https://evil.example', 'https://localhost:4200', 'http://localhost:4201'] as $origin) {
            $ceremony = $this->postJson('/auth/v1/passkeys/sign-in/options')->json();
            $this->postJson('/auth/v1/passkeys/sign-in', [
                'handle' => $ceremony['handle'],
                'credential' => $this->assertion($authenticator, $ceremony['options']['challenge'], counter: 1, userHandle: (string) $user->id, origin: $origin),
            ])->assertUnauthorized()->assertJsonPath('code', 'invalid_passkey');
        }

        // Signed for another relying party.
        $ceremony = $this->postJson('/auth/v1/passkeys/sign-in/options')->json();
        $this->postJson('/auth/v1/passkeys/sign-in', [
            'handle' => $ceremony['handle'],
            'credential' => $this->assertion($authenticator, $ceremony['options']['challenge'], counter: 1, userHandle: (string) $user->id, rpId: 'evil.example'),
        ])->assertUnauthorized();

        $this->assertDatabaseHas('auth_audit_log', ['event' => 'passkey_failed']);
    }

    public function test_a_challenge_is_answered_once(): void
    {
        $user = $this->makeUser();
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);
        $authenticator = $this->authenticator();

        $options = $this->send($device, 'POST', '/auth/v1/passkeys/options')->assertOk()->json('options');
        $this->send($device, 'POST', '/auth/v1/passkeys', ['credential' => $this->attestation($authenticator, $options['challenge'])])->assertCreated();

        // The same answer again, then another authenticator on the challenge already used.
        $this->send($device, 'POST', '/auth/v1/passkeys', ['credential' => $this->attestation($authenticator, $options['challenge'])])->assertStatus(422);
        $this->send($device, 'POST', '/auth/v1/passkeys', ['credential' => $this->attestation($this->authenticator(), $options['challenge'])])->assertStatus(422);
        $this->assertDatabaseCount('auth_webauthn_credentials', 1);

        $ceremony = $this->postJson('/auth/v1/passkeys/sign-in/options')->json();
        $answer = ['handle' => $ceremony['handle'], 'credential' => $this->assertion($authenticator, $ceremony['options']['challenge'], counter: 1, userHandle: (string) $user->id)];

        $this->postJson('/auth/v1/passkeys/sign-in', $answer)->assertOk();
        $this->postJson('/auth/v1/passkeys/sign-in', $answer)->assertUnauthorized();

        // A fresh signature over the challenge of the first ceremony, sent with the handle of a new one.
        $next = $this->postJson('/auth/v1/passkeys/sign-in/options')->json();
        $this->postJson('/auth/v1/passkeys/sign-in', [
            'handle' => $next['handle'],
            'credential' => $this->assertion($authenticator, $ceremony['options']['challenge'], counter: 2, userHandle: (string) $user->id),
        ])->assertUnauthorized();

        // A handle the server never gave.
        $this->postJson('/auth/v1/passkeys/sign-in', ['handle' => str_repeat('a', 64), 'credential' => $answer['credential']])->assertUnauthorized();
    }

    public function test_a_wrong_signature_an_unverified_user_or_an_unknown_passkey_is_refused(): void
    {
        $user = $this->makeUser();
        $authenticator = $this->register($user);
        $stranger = $this->authenticator();

        $attempts = [
            // Signed by another key under the id of the registered passkey.
            fn (string $challenge): array => $this->assertion(['id' => $authenticator['id']] + $stranger, $challenge, counter: 1, userHandle: (string) $user->id),
            // The person was present but not verified (no PIN, no biometrics).
            fn (string $challenge): array => $this->assertion($authenticator, $challenge, counter: 1, userHandle: (string) $user->id, flags: 0x01),
            // A passkey the server never saw.
            fn (string $challenge): array => $this->assertion($stranger, $challenge, counter: 1, userHandle: (string) $user->id),
            // The right passkey, presented for another account.
            fn (string $challenge): array => $this->assertion($authenticator, $challenge, counter: 1, userHandle: (string) ($user->id + 1)),
        ];

        foreach ($attempts as $attempt) {
            $ceremony = $this->postJson('/auth/v1/passkeys/sign-in/options')->json();
            $this->postJson('/auth/v1/passkeys/sign-in', ['handle' => $ceremony['handle'], 'credential' => $attempt($ceremony['options']['challenge'])])
                ->assertUnauthorized()
                ->assertJsonPath('code', 'invalid_passkey');
        }

        // The signed data altered in transit (a higher counter).
        $ceremony = $this->postJson('/auth/v1/passkeys/sign-in/options')->json();
        $credential = $this->assertion($authenticator, $ceremony['options']['challenge'], counter: 1, userHandle: (string) $user->id);
        $credential['response']['authenticatorData'] = $this->encode($this->authenticatorData(self::RP_ID, 0x05, 9));
        $this->postJson('/auth/v1/passkeys/sign-in', ['handle' => $ceremony['handle'], 'credential' => $credential])->assertUnauthorized();

        $this->assertSame(0, WebAuthnCredential::query()->sole()->sign_count);
        $this->assertDatabaseMissing('auth_audit_log', ['event' => 'passkey_used']);
    }

    public function test_a_signature_counter_going_back_is_refused(): void
    {
        $user = $this->makeUser();
        $authenticator = $this->register($user);

        $signIn = function (int $counter) use ($authenticator, $user) {
            $ceremony = $this->postJson('/auth/v1/passkeys/sign-in/options')->json();

            return $this->postJson('/auth/v1/passkeys/sign-in', [
                'handle' => $ceremony['handle'],
                'credential' => $this->assertion($authenticator, $ceremony['options']['challenge'], counter: $counter, userHandle: (string) $user->id),
            ]);
        };

        $signIn(5)->assertOk();
        $signIn(3)->assertUnauthorized();
        $signIn(5)->assertUnauthorized();
        $this->assertSame(5, WebAuthnCredential::query()->sole()->sign_count);

        $signIn(6)->assertOk();
        $this->assertSame(6, WebAuthnCredential::query()->sole()->sign_count);
    }

    public function test_a_blocked_or_banned_account_does_not_sign_in(): void
    {
        $user = $this->makeUser();
        $authenticator = $this->register($user);

        $signIn = function (int $counter) use ($authenticator, $user) {
            $ceremony = $this->postJson('/auth/v1/passkeys/sign-in/options')->json();

            return $this->postJson('/auth/v1/passkeys/sign-in', [
                'handle' => $ceremony['handle'],
                'credential' => $this->assertion($authenticator, $ceremony['options']['challenge'], counter: $counter, userHandle: (string) $user->id),
            ]);
        };

        $user->forceFill(['is_blocked' => true])->saveQuietly();
        $signIn(1)->assertForbidden()->assertJsonPath('code', 'user_blocked')->assertJsonMissingPath('access_token');

        $user->forceFill(['is_blocked' => false, 'banned_until' => now()->addHour()])->saveQuietly();
        $signIn(2)->assertForbidden()->assertJsonPath('code', 'user_banned')->assertJsonMissingPath('access_token');

        $user->forceFill(['banned_until' => null])->saveQuietly();
        $signIn(3)->assertOk();
    }

    public function test_only_its_owner_deletes_a_passkey_and_deleting_the_account_deletes_its_passkeys(): void
    {
        $owner = $this->makeUser();
        $this->register($owner);
        $passkey = WebAuthnCredential::query()->sole();

        $other = $this->tokenDevice($this->tokenLogin($this->makeUser())['token']);
        $this->send($other, 'GET', '/auth/v1/passkeys')->assertOk()->assertJsonCount(0, 'passkeys');
        $this->send($other, 'DELETE', '/auth/v1/passkeys/'.$passkey->id)->assertNotFound();
        $this->assertDatabaseHas('auth_webauthn_credentials', ['id' => $passkey->id]);

        $this->app['auth']->forgetGuards();
        $this->deleteJson('/auth/v1/passkeys/'.$passkey->id)->assertUnauthorized();

        $device = $this->tokenDevice($this->tokenLogin($owner)['token']);
        $this->send($device, 'DELETE', '/auth/v1/passkeys/'.$passkey->id)->assertOk()->assertJsonPath('id', $passkey->id);
        $this->assertDatabaseMissing('auth_webauthn_credentials', ['id' => $passkey->id]);
        $this->assertDatabaseHas('auth_audit_log', ['event' => 'passkey_deleted', 'user_id' => $owner->id]);

        $this->register($owner);
        $owner->forceDelete();
        $this->assertDatabaseCount('auth_webauthn_credentials', 0);
    }

    public function test_adding_or_removing_a_passkey_needs_a_recent_authentication(): void
    {
        $user = $this->makeUser();
        $this->register($user);
        $passkey = WebAuthnCredential::query()->sole();
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);

        $this->travel(10)->minutes();

        $this->send($device, 'GET', '/auth/v1/passkeys')->assertOk();
        $this->send($device, 'POST', '/auth/v1/passkeys/options')->assertForbidden()->assertJsonPath('reauthentication_required', true);
        $this->send($device, 'DELETE', '/auth/v1/passkeys/'.$passkey->id)->assertForbidden()->assertJsonPath('reauthentication_required', true);

        $this->send($device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->send($device, 'POST', '/auth/v1/passkeys/options')->assertOk();
    }

    public function test_registering_a_passkey_through_the_factor_routes_needs_a_recent_authentication(): void
    {
        $user = $this->makeUser();
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);

        // Past the re-authentication window: the factor routes must not be a
        // way around what POST /passkeys asks for.
        $this->travel(((int) config('supabase-auth.reauth.window_minutes', 5)) + 1)->minutes();

        $this->send($device, 'POST', '/auth/v1/factors', ['factor_type' => 'webauthn'])
            ->assertForbidden()
            ->assertJsonPath('reauthentication_required', true);

        $this->assertDatabaseCount('auth_webauthn_credentials', 0);
    }

    public function test_the_passkeys_are_the_webauthn_second_factor(): void
    {
        $user = $this->makeUser();
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);
        $authenticator = $this->authenticator();

        // No passkey yet: enrolling the factor registers the first one.
        $enrolled = $this->send($device, 'POST', '/auth/v1/factors', ['factor_type' => 'webauthn', 'friendly_name' => 'Security key'])
            ->assertCreated()
            ->assertJsonPath('type', 'webauthn')
            ->assertJsonPath('status', 'unverified')
            ->assertJsonPath('webauthn.type', 'create')
            ->json();

        $verified = $this->send($device, 'POST', '/auth/v1/factors/'.$enrolled['id'].'/verify', [
            'webauthn' => $this->attestation($authenticator, $enrolled['webauthn']['options']['challenge']),
        ])->assertOk()->assertJsonPath('aal', 'aal2')->json();

        $this->assertSame('verified', MfaFactor::query()->findOrFail($enrolled['id'])->status);
        $this->assertDatabaseHas('auth_webauthn_credentials', ['user_id' => $user->id, 'friendly_name' => 'Security key']);

        // A new login is aal1 again and has to show the passkey.
        $login = $this->tokenLogin($user, 'tablet');
        $this->assertTrue($login['response']['mfa_required']);
        $second = $this->tokenDevice($login['token']);

        // A password alone neither adds a passkey nor removes the only one.
        $this->send($second, 'POST', '/auth/v1/passkeys/options')->assertForbidden()->assertJsonPath('aal_required', 'aal2');
        $this->send($second, 'DELETE', '/auth/v1/passkeys/'.WebAuthnCredential::query()->sole()->id)->assertForbidden();

        $challenge = $this->send($second, 'POST', '/auth/v1/factors/'.$enrolled['id'].'/challenge')
            ->assertCreated()
            ->assertJsonPath('webauthn.type', 'get')
            ->json();
        $this->assertSame([$this->encode($authenticator['id'])], array_column($challenge['webauthn']['options']['allowCredentials'], 'id'));

        $this->send($second, 'POST', '/auth/v1/factors/'.$enrolled['id'].'/verify', [
            'challenge_id' => $challenge['id'],
            'webauthn' => $this->assertion($this->authenticator(), $challenge['webauthn']['options']['challenge'], counter: 1),
        ])->assertStatus(401)->assertJsonPath('code', 'invalid_code');

        $challenge = $this->send($second, 'POST', '/auth/v1/factors/'.$enrolled['id'].'/challenge')->assertCreated()->json();
        $elevated = $this->send($second, 'POST', '/auth/v1/factors/'.$enrolled['id'].'/verify', [
            'challenge_id' => $challenge['id'],
            'webauthn' => $this->assertion($authenticator, $challenge['webauthn']['options']['challenge'], counter: 1),
        ])->assertOk()->assertJsonPath('aal', 'aal2')->json();

        // The last passkey takes the factor with it.
        $second = $this->tokenDevice($elevated['access_token']);
        $this->send($second, 'DELETE', '/auth/v1/passkeys/'.WebAuthnCredential::query()->sole()->id)->assertOk();
        $this->assertDatabaseMissing('auth_mfa_factors', ['id' => $enrolled['id']]);
        $this->assertNotEmpty($verified['access_token']);
    }

    public function test_everything_answers_not_found_while_the_feature_is_off(): void
    {
        $user = $this->makeUser();
        $authenticator = $this->register($user);
        $passkey = WebAuthnCredential::query()->sole();
        $ceremony = $this->postJson('/auth/v1/passkeys/sign-in/options')->json();
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);

        config(['supabase-auth.webauthn.enabled' => false]);

        $this->postJson('/auth/v1/passkeys/sign-in/options')->assertNotFound()->assertJsonPath('code', 'disabled');
        $this->postJson('/auth/v1/passkeys/sign-in', [
            'handle' => $ceremony['handle'],
            'credential' => $this->assertion($authenticator, $ceremony['options']['challenge'], counter: 1, userHandle: (string) $user->id),
        ])->assertNotFound();

        $this->send($device, 'GET', '/auth/v1/passkeys')->assertNotFound();
        $this->send($device, 'POST', '/auth/v1/passkeys/options')->assertNotFound();
        $this->send($device, 'POST', '/auth/v1/passkeys', ['credential' => ['id' => 'x']])->assertNotFound();
        $this->send($device, 'DELETE', '/auth/v1/passkeys/'.$passkey->id)->assertNotFound();
        $this->send($device, 'POST', '/auth/v1/factors', ['factor_type' => 'webauthn'])->assertStatus(422)->assertJsonPath('code', 'unsupported_factor');

        $this->assertDatabaseHas('auth_webauthn_credentials', ['id' => $passkey->id]);
    }

    /**
     * Registers a new authenticator for the account through the routes.
     *
     * @return array{id: string, key: \OpenSSLAsymmetricKey, cose: string}
     */
    private function register(User $user): array
    {
        $device = $this->tokenDevice($this->tokenLogin($user, 'registration')['token']);
        $authenticator = $this->authenticator();

        $options = $this->send($device, 'POST', '/auth/v1/passkeys/options')->assertOk()->json('options');
        $this->send($device, 'POST', '/auth/v1/passkeys', ['credential' => $this->attestation($authenticator, $options['challenge'])])->assertCreated();

        return $authenticator;
    }

    /**
     * A software authenticator: a credential id and an ES256 key pair, the
     * public half as the COSE key the server stores.
     *
     * @return array{id: string, key: \OpenSSLAsymmetricKey, cose: string}
     */
    private function authenticator(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);

        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

        return [
            'id' => random_bytes(32),
            'key' => $key,
            // CBOR map {1 (kty): 2 (EC2), 3 (alg): -7 (ES256), -1 (crv): 1 (P-256), -2: x, -3: y}.
            'cose' => "\xA5\x01\x02\x03\x26\x20\x01\x21\x58\x20".$x."\x22\x58\x20".$y,
        ];
    }

    /**
     * What navigator.credentials.create() returns, as JSON: a `none`
     * attestation carrying the new credential.
     *
     * @param  array{id: string, key: \OpenSSLAsymmetricKey, cose: string}  $authenticator
     * @return array<string, mixed>
     */
    private function attestation(array $authenticator, string $challenge, string $origin = self::SPA_ORIGIN, int $flags = 0x45): array
    {
        // Flags: user present (0x01), user verified (0x04), attested credential data (0x40).
        $authData = $this->authenticatorData(self::RP_ID, $flags, 0)
            .str_repeat("\0", 16)
            .pack('n', strlen($authenticator['id'])).$authenticator['id']
            .$authenticator['cose'];

        // CBOR map {"fmt": "none", "attStmt": {}, "authData": bytes}.
        $attestationObject = "\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58".chr(strlen($authData)).$authData;

        return [
            'id' => $this->encode($authenticator['id']),
            'rawId' => $this->encode($authenticator['id']),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $this->encode($this->clientData('webauthn.create', $challenge, $origin)),
                'attestationObject' => $this->encode($attestationObject),
                'transports' => ['internal'],
            ],
        ];
    }

    /**
     * What navigator.credentials.get() returns, as JSON: the authenticator
     * data and the client data, signed with the private key.
     *
     * @param  array{id: string, key: \OpenSSLAsymmetricKey, cose: string}  $authenticator
     * @return array<string, mixed>
     */
    private function assertion(
        array $authenticator,
        string $challenge,
        int $counter,
        ?string $userHandle = null,
        string $origin = self::SPA_ORIGIN,
        string $rpId = self::RP_ID,
        int $flags = 0x05,
    ): array {
        $authData = $this->authenticatorData($rpId, $flags, $counter);
        $clientData = $this->clientData('webauthn.get', $challenge, $origin);

        $this->assertTrue(openssl_sign($authData.hash('sha256', $clientData, true), $signature, $authenticator['key'], OPENSSL_ALGO_SHA256));

        return [
            'id' => $this->encode($authenticator['id']),
            'rawId' => $this->encode($authenticator['id']),
            'type' => 'public-key',
            'response' => array_filter([
                'clientDataJSON' => $this->encode($clientData),
                'authenticatorData' => $this->encode($authData),
                'signature' => $this->encode($signature),
                'userHandle' => $userHandle === null ? null : $this->encode($userHandle),
            ]),
        ];
    }

    /** SHA-256 of the relying party id, the flags, the signature counter. */
    private function authenticatorData(string $rpId, int $flags, int $counter): string
    {
        return hash('sha256', $rpId, true).chr($flags).pack('N', $counter);
    }

    private function clientData(string $type, string $challenge, string $origin): string
    {
        return (string) json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    }

    private function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private function decode(string $encoded): string
    {
        return (string) base64_decode(strtr($encoded, '-_', '+/'), true);
    }
}
