<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Testing\TestResponse;
use OneLogin\Saml2\Utils;
use SupabaseLaravel\Auth\Models\Identity;
use SupabaseLaravel\Auth\Models\SsoProvider;

/**
 * Single sign-on with SAML 2.0 against a fake identity provider: its
 * certificate and key are made for the tests, and its responses are built
 * and signed here.
 */
class SsoSamlTest extends SsoTestCase
{
    private const IDP = 'https://idp.example.com/saml';

    /** @var array{key: string, certificate: string}|null */
    private static ?array $idp = null;

    /** @var array{key: string, certificate: string}|null */
    private static ?array $stranger = null;

    private SsoProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        self::$idp ??= self::makeCertificate();
        self::$stranger ??= self::makeCertificate();

        $this->provider = SsoProvider::query()->create([
            'type' => SsoProvider::TYPE_SAML,
            'name' => 'Corp SAML',
            'domains' => ['corp.example'],
            'enabled' => true,
            'config' => [
                'auto_provision' => false,
                'idp_entity_id' => self::IDP,
                'idp_sso_url' => 'https://idp.example.com/saml/sso',
                'idp_certificates' => [self::$idp['certificate']],
                'email_attribute' => null,
                'name_id_format' => 'urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified',
            ],
        ]);
    }

    public function test_a_signed_answer_to_our_request_opens_the_account(): void
    {
        $user = $this->account('ada@corp.example');

        $browser = ['jar' => []];
        $started = $this->start($browser);

        $this->assertStringStartsWith('https://idp.example.com/saml/sso?', $started['url']);
        $this->assertStringContainsString($this->acs(), $started['xml']);
        $this->assertStringContainsString($this->entityId(), $started['xml']);

        $landing = $this->landing($this->post_($started, $this->signed($this->response($started['id'], 'ada@corp.example'))));
        $this->assertArrayNotHasKey('error', $landing);

        $this->send($browser, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
        $this->send($browser, 'GET', '/auth/v1/user')->assertOk()->assertJsonPath('user.id', $user->id);

        $this->assertDatabaseHas('auth_identities', ['provider_id' => $this->provider->id, 'subject' => 'ada@corp.example', 'user_id' => $user->id]);
        $this->assertDatabaseHas('auth_audit_log', ['event' => 'sso_signed_in', 'user_id' => $user->id]);
    }

    public function test_the_code_of_a_saml_sign_in_is_useless_to_another_browser(): void
    {
        $this->account('ada@corp.example');

        $browser = ['jar' => []];
        $started = $this->start($browser);
        $landing = $this->landing($this->post_($started, $this->signed($this->response($started['id'], 'ada@corp.example'))));

        $victim = ['jar' => []];
        $this->send($victim, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']])->assertUnauthorized();
        $this->send($browser, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']])->assertOk();
    }

    public function test_the_e_mail_can_come_from_an_attribute_and_the_account_be_created(): void
    {
        $this->provider->update(['config' => ['auto_provision' => true, 'email_attribute' => 'mail'] + $this->provider->config]);

        $browser = ['jar' => []];
        $started = $this->start($browser);
        $xml = $this->response($started['id'], 'opaque-id-42', attributes: ['mail' => 'grace@corp.example', 'givenName' => 'Grace', 'sn' => 'Hopper']);
        $landing = $this->landing($this->post_($started, $this->signed($xml)));

        $this->send($browser, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']])
            ->assertOk()
            ->assertJsonPath('user.email', 'grace@corp.example')
            ->assertJsonPath('user.last_name', 'Hopper')
            ->assertJsonPath('user.roles', ['user']);

        $this->assertDatabaseHas('auth_identities', ['provider_id' => $this->provider->id, 'subject' => 'opaque-id-42']);
    }

    public function test_an_answer_that_is_not_signed_by_the_provider_is_refused(): void
    {
        $this->account('ada@corp.example');
        $browser = ['jar' => []];

        $forgeries = [
            'unsigned' => fn (string $id): string => $this->response($id, 'ada@corp.example'),
            'signed by a stranger' => fn (string $id): string => $this->signed($this->response($id, 'ada@corp.example'), self::$stranger),
            'changed after the signature' => fn (string $id): string => str_replace(
                '>mallory@corp.example<', '>ada@corp.example<', $this->signed($this->response($id, 'mallory@corp.example')),
            ),
        ];

        foreach ($forgeries as $name => $forge) {
            $started = $this->start($browser);
            $landing = $this->landing($this->post_($started, $forge($started['id'])));

            $this->assertSame('invalid_saml_response', $landing['error'] ?? null, $name);
            $this->assertArrayNotHasKey('code', $landing, $name);
        }

        $this->assertSame(0, Identity::query()->count());
        $this->assertDatabaseHas('auth_audit_log', ['event' => 'sso_failed']);
    }

    public function test_an_answer_for_somebody_else_or_out_of_time_is_refused(): void
    {
        $this->account('ada@corp.example');
        $browser = ['jar' => []];

        $cases = [
            'wrong audience' => ['audience' => 'https://another-sp.example.com/metadata'],
            'no audience' => ['audience' => null],
            'expired' => ['notOnOrAfter' => time() - 600],
            'not yet valid' => ['notBefore' => time() + 600],
            'another recipient' => ['recipient' => 'https://another-sp.example.com/acs'],
            'another destination' => ['destination' => 'https://api.example.test/auth/v1/sso/saml/acs'],
            'another issuer' => ['issuer' => 'https://evil.example.com/saml'],
            'the answer to another request' => ['inResponseTo' => '_another_request'],
        ];

        foreach ($cases as $name => $overrides) {
            $started = $this->start($browser);
            $xml = $this->response($overrides['inResponseTo'] ?? $started['id'], 'ada@corp.example', $overrides);
            $landing = $this->landing($this->post_($started, $this->signed($xml)));

            $this->assertSame('invalid_saml_response', $landing['error'] ?? null, $name);
        }

        $this->assertSame(0, Identity::query()->count());
    }

    public function test_a_sign_in_started_at_the_provider_is_refused(): void
    {
        $this->account('ada@corp.example');
        $uri = '/auth/v1/sso/saml/acs/'.$this->provider->id;

        // No request of ours: no RelayState, an unknown one, or no InResponseTo.
        $unsolicited = base64_encode($this->signed($this->response(null, 'ada@corp.example')));

        $this->fromOutside([], 'POST', $uri, ['SAMLResponse' => $unsolicited])->assertStatus(400)->assertJsonPath('code', 'invalid_state');
        $this->fromOutside([], 'POST', $uri, ['SAMLResponse' => $unsolicited, 'RelayState' => 'made-up'])->assertStatus(400);

        $browser = ['jar' => []];
        $started = $this->start($browser);
        $landing = $this->landing($this->post_($started, $this->signed($this->response(null, 'ada@corp.example'))));
        $this->assertSame('invalid_saml_response', $landing['error']);

        // A RelayState of another provider does not open this one.
        $other = SsoProvider::query()->create(['domains' => ['other.example'], 'name' => 'Other'] + $this->provider->only(['type', 'enabled', 'config']));
        $started = $this->start($browser);
        $this->fromOutside([], 'POST', '/auth/v1/sso/saml/acs/'.$other->id, [
            'SAMLResponse' => base64_encode($this->signed($this->response($started['id'], 'ada@corp.example'))),
            'RelayState' => $started['state'],
        ])->assertStatus(400);

        $this->assertSame(0, Identity::query()->count());
    }

    public function test_an_assertion_is_taken_once(): void
    {
        $this->account('ada@corp.example');

        $browser = ['jar' => []];
        $started = $this->start($browser);
        $answer = $this->signed($this->response($started['id'], 'ada@corp.example', ['assertionId' => '_assertion_1']));

        $this->assertArrayHasKey('code', $this->landing($this->post_($started, $answer)));

        // The same post again: its request is already answered.
        $this->post_($started, $answer)->assertStatus(400)->assertJsonPath('code', 'invalid_state');

        // The same assertion presented as the answer to a later request.
        $later = $this->start($browser);
        $replayed = $this->signed($this->response($later['id'], 'ada@corp.example', ['assertionId' => '_assertion_1']));
        $this->assertSame('invalid_saml_response', $this->landing($this->post_($later, $replayed))['error']);

        $fresh = $this->start($browser);
        $this->assertArrayHasKey('code', $this->landing($this->post_($fresh, $this->signed($this->response($fresh['id'], 'ada@corp.example')))));
    }

    public function test_an_address_outside_the_domains_of_the_provider_is_refused(): void
    {
        $this->account('mallory@elsewhere.example');

        $browser = ['jar' => []];
        $started = $this->start($browser);
        $landing = $this->landing($this->post_($started, $this->signed($this->response($started['id'], 'mallory@elsewhere.example'))));

        $this->assertSame('email_domain_not_allowed', $landing['error']);
        $this->assertSame(0, Identity::query()->count());
    }

    public function test_the_metadata_names_the_entity_and_the_consumer(): void
    {
        $metadata = $this->fromOutside([], 'GET', '/auth/v1/sso/saml/metadata/'.$this->provider->id)->assertOk();

        $this->assertStringContainsString('application/xml', (string) $metadata->headers->get('Content-Type'));
        $this->assertStringContainsString('entityID="'.$this->entityId().'"', (string) $metadata->getContent());
        $this->assertStringContainsString('Location="'.$this->acs().'"', (string) $metadata->getContent());

        $this->fromOutside([], 'GET', '/auth/v1/sso/saml/metadata/'.fake()->uuid())->assertNotFound();
    }

    /**
     * POST /auth/v1/sso from the front end, and what the request sent to
     * the provider contains.
     *
     * @param  array<string, mixed>  $browser
     * @return array{url: string, state: string, id: string, xml: string}
     */
    private function start(array &$browser): array
    {
        $url = (string) $this->send($browser, 'POST', '/auth/v1/sso', ['email' => 'ada@corp.example'])->assertOk()->json('url');
        $query = $this->queryOf($url);
        $xml = (string) gzinflate((string) base64_decode($query['SAMLRequest'], true));

        $this->assertSame(1, preg_match('/\bID="([^"]+)"/', $xml, $match));

        return ['url' => $url, 'state' => $query['RelayState'], 'id' => $match[1], 'xml' => $xml];
    }

    /**
     * The identity provider posts its answer (from its own site: no cookie).
     *
     * @param  array{state: string}  $started
     */
    private function post_(array $started, string $xml): TestResponse
    {
        return $this->fromOutside([], 'POST', '/auth/v1/sso/saml/acs/'.$this->provider->id, [
            'SAMLResponse' => base64_encode($xml),
            'RelayState' => $started['state'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, string>  $attributes
     */
    private function response(?string $inResponseTo, string $nameId, array $overrides = [], array $attributes = []): string
    {
        $instant = gmdate('Y-m-d\TH:i:s\Z');
        $notBefore = gmdate('Y-m-d\TH:i:s\Z', (int) ($overrides['notBefore'] ?? time() - 60));
        $notOnOrAfter = gmdate('Y-m-d\TH:i:s\Z', (int) ($overrides['notOnOrAfter'] ?? time() + 300));
        $issuer = (string) ($overrides['issuer'] ?? self::IDP);
        $destination = (string) ($overrides['destination'] ?? $this->acs());
        $recipient = (string) ($overrides['recipient'] ?? $this->acs());
        $assertionId = (string) ($overrides['assertionId'] ?? '_'.bin2hex(random_bytes(16)));
        $audience = array_key_exists('audience', $overrides) ? $overrides['audience'] : $this->entityId();
        $inResponseToAttribute = $inResponseTo === null ? '' : ' InResponseTo="'.$inResponseTo.'"';

        $audienceRestriction = $audience === null ? '' : '<saml:AudienceRestriction><saml:Audience>'.$audience.'</saml:Audience></saml:AudienceRestriction>';
        $statements = '';

        foreach ($attributes as $name => $value) {
            $statements .= '<saml:Attribute Name="'.$name.'"><saml:AttributeValue xmlns:xs="http://www.w3.org/2001/XMLSchema" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:type="xs:string">'.$value.'</saml:AttributeValue></saml:Attribute>';
        }

        $attributeStatement = $statements === '' ? '' : '<saml:AttributeStatement>'.$statements.'</saml:AttributeStatement>';

        return '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
            .' ID="_'.bin2hex(random_bytes(16)).'" Version="2.0" IssueInstant="'.$instant.'" Destination="'.$destination.'"'.$inResponseToAttribute.'>'
            .'<saml:Issuer>'.$issuer.'</saml:Issuer>'
            .'<samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status>'
            .'<saml:Assertion ID="'.$assertionId.'" Version="2.0" IssueInstant="'.$instant.'">'
            .'<saml:Issuer>'.$issuer.'</saml:Issuer>'
            .'<saml:Subject>'
            .'<saml:NameID Format="urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified">'.$nameId.'</saml:NameID>'
            .'<saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer">'
            .'<saml:SubjectConfirmationData NotOnOrAfter="'.$notOnOrAfter.'" Recipient="'.$recipient.'"'.$inResponseToAttribute.'/>'
            .'</saml:SubjectConfirmation>'
            .'</saml:Subject>'
            .'<saml:Conditions NotBefore="'.$notBefore.'" NotOnOrAfter="'.$notOnOrAfter.'">'.$audienceRestriction.'</saml:Conditions>'
            .'<saml:AuthnStatement AuthnInstant="'.$instant.'" SessionIndex="_session">'
            .'<saml:AuthnContext><saml:AuthnContextClassRef>urn:oasis:names:tc:SAML:2.0:ac:classes:PasswordProtectedTransport</saml:AuthnContextClassRef></saml:AuthnContext>'
            .'</saml:AuthnStatement>'
            .$attributeStatement
            .'</saml:Assertion>'
            .'</samlp:Response>';
    }

    /**
     * The whole response signed (enveloped signature, RSA-SHA256).
     *
     * @param  array{key: string, certificate: string}|null  $with
     */
    private function signed(string $xml, ?array $with = null): string
    {
        $with ??= self::$idp;

        return Utils::addSign($xml, $with['key'] ?? '', $with['certificate'] ?? '');
    }

    private function acs(): string
    {
        return self::API.'/auth/v1/sso/saml/acs/'.$this->provider->id;
    }

    private function entityId(): string
    {
        return self::API.'/auth/v1/sso/saml/metadata/'.$this->provider->id;
    }

    private function account(string $email): User
    {
        $user = $this->makeUser();
        $user->forceFill(['email' => $email])->saveQuietly();

        return $user;
    }

    /**
     * @return array{key: string, certificate: string}
     */
    private static function makeCertificate(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key, 'OpenSSL could not make a key (is OPENSSL_CONF set?)');

        $request = openssl_csr_new(['commonName' => 'idp.example.com'], $key, ['digest_alg' => 'sha256']);
        self::assertNotFalse($request);
        self::assertNotTrue($request);

        $certificate = openssl_csr_sign($request, null, $key, 30, ['digest_alg' => 'sha256']);
        self::assertNotFalse($certificate);

        openssl_pkey_export($key, $pem);
        openssl_x509_export($certificate, $out);

        return ['key' => (string) $pem, 'certificate' => (string) $out];
    }
}
