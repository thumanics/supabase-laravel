<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Services\Vault\Vault;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SupabaseLaravel\Auth\Models\Identity;
use SupabaseLaravel\Auth\Models\SsoProvider;

/**
 * /auth/v1/admin/sso/providers: administrators only, every field
 * validated, the client secret written and never read back, and no URL
 * the server would fetch inside its own network.
 */
class SsoAdminTest extends SsoTestCase
{
    private const URI = '/auth/v1/admin/sso/providers';

    /** @var array<string, mixed> */
    private array $admin = ['jar' => []];

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->browserLogin($this->makeUser('admin'));
    }

    public function test_a_member_and_a_guest_are_refused(): void
    {
        $provider = SsoProvider::query()->create(['type' => 'oidc', 'name' => 'Okta', 'domains' => ['corp.example'], 'config' => []]);
        $member = $this->browserLogin($this->makeUser());
        $guest = ['jar' => []];

        foreach ([[$member, 403], [$guest, 401]] as [$device, $status]) {
            $this->send($device, 'GET', self::URI)->assertStatus($status);
            $this->send($device, 'POST', self::URI, $this->oidc())->assertStatus($status);
            $this->send($device, 'GET', self::URI.'/'.$provider->id)->assertStatus($status);
            $this->send($device, 'PUT', self::URI.'/'.$provider->id, $this->oidc())->assertStatus($status);
            $this->send($device, 'DELETE', self::URI.'/'.$provider->id)->assertStatus($status);
        }

        $this->assertSame(1, SsoProvider::query()->count());
    }

    public function test_the_client_secret_is_stored_encrypted_and_never_returned(): void
    {
        $created = $this->send($this->admin, 'POST', self::URI, $this->oidc(['domains' => ['Corp.Example', 'corp.example.org']]))
            ->assertCreated()
            ->assertJsonPath('type', 'oidc')
            ->assertJsonPath('domains', ['corp.example', 'corp.example.org'])
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('config.has_client_secret', true)
            ->assertJsonPath('config.auto_provision', false)
            ->assertJsonPath('config.require_verified_email', true)
            ->assertJsonPath('config.scopes', 'openid email profile')
            ->assertJsonPath('service_provider.redirect_uri', self::API.'/auth/v1/sso/callback')
            ->assertJsonMissingPath('config.client_secret');

        $id = (string) $created->json('id');
        $stored = (string) DB::table('auth_sso_providers')->where('id', $id)->value('config');

        $this->assertStringNotContainsString('s3cret-value', $stored);
        $this->assertSame('s3cret-value', SsoProvider::query()->findOrFail($id)->clientSecret());

        foreach ([$created, $this->send($this->admin, 'GET', self::URI), $this->send($this->admin, 'GET', self::URI.'/'.$id)] as $response) {
            $this->assertStringNotContainsString('s3cret-value', (string) $response->getContent());
            $this->assertStringNotContainsString('"client_secret"', (string) $response->getContent());
        }

        // Left out of an update, the secret is kept...
        $this->send($this->admin, 'PUT', self::URI.'/'.$id, $this->oidc(['name' => 'Renamed', 'config' => ['client_secret' => null, 'auto_provision' => true]]))
            ->assertOk()
            ->assertJsonPath('name', 'Renamed')
            ->assertJsonPath('config.auto_provision', true)
            ->assertJsonPath('config.has_client_secret', true);
        $this->assertSame('s3cret-value', SsoProvider::query()->findOrFail($id)->clientSecret());

        // ...but never for another issuer, which would be sent it.
        $this->send($this->admin, 'PUT', self::URI.'/'.$id, $this->oidc(['config' => ['client_secret' => null, 'issuer' => 'https://other-idp.example.com']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('config.client_secret');

        // The type of a provider does not change.
        $this->send($this->admin, 'PUT', self::URI.'/'.$id, $this->oidc(['type' => 'saml']))->assertStatus(422)->assertJsonValidationErrors('type');

        $this->assertDatabaseHas('auth_audit_log', ['event' => 'sso_provider_created']);
        $this->assertDatabaseHas('auth_audit_log', ['event' => 'sso_provider_updated']);
        $this->assertStringNotContainsString('s3cret-value', (string) json_encode(DB::table('auth_audit_log')->pluck('payload')));
    }

    public function test_a_domain_belongs_to_one_enabled_provider(): void
    {
        $first = (string) $this->send($this->admin, 'POST', self::URI, $this->oidc())->assertCreated()->json('id');

        $this->send($this->admin, 'POST', self::URI, $this->oidc(['name' => 'Second', 'domains' => ['other.example', 'CORP.example']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('domains');

        // Prepared disabled, it cannot be enabled while the domain is taken.
        $second = (string) $this->send($this->admin, 'POST', self::URI, $this->oidc(['name' => 'Second', 'enabled' => false]))->assertCreated()->json('id');
        $this->send($this->admin, 'PUT', self::URI.'/'.$second, $this->oidc(['name' => 'Second', 'enabled' => true, 'config' => ['client_secret' => null]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('domains');

        // Saving a provider again does not conflict with itself.
        $this->send($this->admin, 'PUT', self::URI.'/'.$first, $this->oidc(['config' => ['client_secret' => null]]))->assertOk();

        $this->send($this->admin, 'PUT', self::URI.'/'.$first, $this->oidc(['enabled' => false, 'config' => ['client_secret' => null]]))->assertOk();
        $this->send($this->admin, 'PUT', self::URI.'/'.$second, $this->oidc(['name' => 'Second', 'enabled' => true, 'config' => ['client_secret' => null]]))->assertOk();
    }

    public function test_an_issuer_must_be_https_and_public(): void
    {
        foreach ([
            'http://idp.example.com',
            'https://localhost',
            'https://127.0.0.1',
            'https://10.0.0.5/realms/corp',
            'https://192.168.1.13:8443',
            'https://169.254.169.254',
            'https://[::1]',
            'https://0x7f.0.0.1',
            'https://2130706433',
            'https://idp.internal',
            'https://user:secret@idp.example.com',
            'ftp://idp.example.com',
            'not a url',
        ] as $issuer) {
            $this->send($this->admin, 'POST', self::URI, $this->oidc(['config' => ['issuer' => $issuer]]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('config.issuer');
        }

        $this->assertSame(0, SsoProvider::query()->count());
    }

    public function test_every_field_is_validated(): void
    {
        $invalid = [
            'type' => ['type' => 'ldap'],
            'name' => ['name' => ''],
            'domains' => ['domains' => []],
            'domains.0' => ['domains' => ['not a domain']],
            'domains.1' => ['domains' => ['corp.example', 'user@corp.example']],
            'config.client_id' => ['config' => ['client_id' => '']],
            'config.client_secret' => ['config' => ['client_secret' => null]],
            'config.scopes' => ['config' => ['scopes' => 'email profile']],
            'config.email_claim' => ['config' => ['email_claim' => 'sub']],
            'config.require_verified_email' => ['config' => ['require_verified_email' => 'maybe']],
            'config.auto_provision' => ['config' => ['auto_provision' => 'yes please']],
        ];

        foreach ($invalid as $field => $overrides) {
            $this->send($this->admin, 'POST', self::URI, $this->oidc($overrides))->assertStatus(422)->assertJsonValidationErrors($field);
        }

        // A setting nobody knows is not stored.
        $this->send($this->admin, 'POST', self::URI, $this->oidc(['config' => ['surprise' => 'x']]))
            ->assertCreated()
            ->assertJsonMissingPath('config.surprise');
    }

    public function test_a_saml_provider_is_registered_with_its_certificate_or_its_metadata(): void
    {
        $certificate = $this->certificate();

        $created = $this->send($this->admin, 'POST', self::URI, $this->saml(['idp_certificates' => [$certificate]]))
            ->assertCreated()
            ->assertJsonPath('type', 'saml')
            ->assertJsonPath('config.idp_entity_id', 'https://idp.example.com/saml')
            ->assertJsonPath('config.name_id_format', 'urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified')
            ->assertJsonMissingPath('config.has_client_secret');

        $id = (string) $created->json('id');
        $created->assertJsonPath('service_provider.acs_url', self::API.'/auth/v1/sso/saml/acs/'.$id)
            ->assertJsonPath('service_provider.entity_id', self::API.'/auth/v1/sso/saml/metadata/'.$id);

        $this->send($this->admin, 'POST', self::URI, $this->saml(['idp_certificates' => ['not a certificate']], ['domains' => ['two.example']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('config.idp_certificates.0');
        $this->send($this->admin, 'POST', self::URI, $this->saml(['idp_certificates' => [$certificate], 'idp_sso_url' => 'http://idp.example.com/sso'], ['domains' => ['two.example']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('config.idp_sso_url');
        $this->send($this->admin, 'POST', self::URI, ['type' => 'saml', 'name' => 'Empty', 'domains' => ['two.example'], 'config' => ['auto_provision' => false]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['config.idp_entity_id', 'config.idp_sso_url', 'config.idp_certificates']);

        // From the metadata of the identity provider, read once when saving.
        $body = preg_replace('/-----[A-Z ]+-----|\s+/', '', $certificate);
        Http::fake(['https://idp.example.com/metadata' => Http::response(
            '<md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" xmlns:ds="http://www.w3.org/2000/09/xmldsig#" entityID="https://idp.example.com/from-metadata">'
            .'<md:IDPSSODescriptor protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">'
            .'<md:KeyDescriptor use="signing"><ds:KeyInfo><ds:X509Data><ds:X509Certificate>'.$body.'</ds:X509Certificate></ds:X509Data></ds:KeyInfo></md:KeyDescriptor>'
            .'<md:SingleSignOnService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="https://idp.example.com/from-metadata/sso"/>'
            .'</md:IDPSSODescriptor></md:EntityDescriptor>',
            200, ['Content-Type' => 'application/xml'],
        )]);

        $fromMetadata = $this->send($this->admin, 'POST', self::URI, [
            'type' => 'saml', 'name' => 'From metadata', 'domains' => ['three.example'],
            'config' => ['metadata_url' => 'https://idp.example.com/metadata'],
        ])
            ->assertCreated()
            ->assertJsonPath('config.idp_entity_id', 'https://idp.example.com/from-metadata')
            ->assertJsonPath('config.idp_sso_url', 'https://idp.example.com/from-metadata/sso');
        $this->assertStringContainsString('BEGIN CERTIFICATE', (string) $fromMetadata->json('config.idp_certificates.0'));

        $this->send($this->admin, 'POST', self::URI, [
            'type' => 'saml', 'name' => 'Inside', 'domains' => ['four.example'],
            'config' => ['metadata_url' => 'https://192.168.1.13/metadata'],
        ])->assertStatus(422)->assertJsonValidationErrors('config.metadata_url');
    }

    public function test_deleting_a_provider_removes_the_links_to_it_not_the_accounts(): void
    {
        $id = (string) $this->send($this->admin, 'POST', self::URI, $this->oidc())->assertCreated()->json('id');
        $user = $this->makeUser();
        Identity::query()->create(['user_id' => $user->id, 'provider_id' => $id, 'subject' => 'subject-1']);

        $this->send($this->admin, 'DELETE', self::URI.'/'.$id)->assertOk()->assertJsonPath('id', $id);

        $this->assertSame(0, SsoProvider::query()->count());
        $this->assertSame(0, Identity::query()->count());
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('auth_audit_log', ['event' => 'sso_provider_deleted']);

        $this->send($this->admin, 'GET', self::URI.'/'.$id)->assertNotFound();
        $this->send($this->admin, 'DELETE', self::URI.'/'.$id)->assertNotFound();
    }

    public function test_the_providers_are_managed_even_while_the_sign_in_is_off(): void
    {
        config(['supabase-auth.sso.enabled' => false]);

        $this->send($this->admin, 'POST', self::URI, $this->oidc())->assertCreated();
        $this->send($this->admin, 'GET', self::URI)->assertOk()->assertJsonCount(1, 'providers');
    }

    public function test_the_client_secret_is_kept_in_the_vault_and_leaves_with_the_provider(): void
    {
        $created = $this->send($this->admin, 'POST', self::URI, $this->oidc())->assertCreated();
        $provider = SsoProvider::query()->findOrFail($created->json('id'));
        $name = 'auth-sso.'.$provider->id.'.client-secret';

        // The row only holds a reference; the value is a secret of the vault.
        $this->assertSame('vault:'.$name, $provider->config['client_secret']);
        $this->assertStringNotContainsString('s3cret-value', (string) json_encode(DB::table('auth_sso_providers')->get()));
        $this->assertSame('s3cret-value', app(Vault::class)->get($name));
        $this->assertSame('s3cret-value', $provider->clientSecret());

        // A new secret is a new version of the same vault entry; none sent keeps it.
        $this->send($this->admin, 'PUT', self::URI.'/'.$provider->id, $this->oidc(['config' => ['client_secret' => 'rotated-value']]))->assertOk();
        $this->assertSame('rotated-value', $provider->refresh()->clientSecret());
        $this->send($this->admin, 'PUT', self::URI.'/'.$provider->id, $this->oidc(['config' => ['client_secret' => null]]))->assertOk();
        $this->assertSame('rotated-value', $provider->refresh()->clientSecret());

        // A secret stored before the vault (encrypted in place) is still read.
        $legacy = SsoProvider::query()->create(['type' => 'oidc', 'name' => 'Legacy', 'domains' => ['legacy.example'], 'enabled' => false, 'config' => ['client_secret' => Crypt::encryptString('old')] + $provider->config]);
        $this->assertSame('old', $legacy->clientSecret());

        $this->send($this->admin, 'DELETE', self::URI.'/'.$provider->id)->assertOk();
        $this->assertFalse(app(Vault::class)->exists($name));
    }

    public function test_the_login_button_the_default_role_and_the_claims_mapping_are_settings_of_a_provider(): void
    {
        $this->send($this->admin, 'POST', self::URI, $this->oidc())->assertCreated()
            ->assertJsonPath('config.show_on_login', false)
            ->assertJsonPath('config.default_role', null)
            ->assertJsonPath('config.claims', ['first_name' => 'given_name', 'last_name' => 'family_name']);

        $this->send($this->admin, 'POST', self::URI, $this->oidc(['domains' => ['other.example'], 'config' => [
            'show_on_login' => true, 'default_role' => 'editor', 'claims' => ['first_name' => 'prenom', 'last_name' => 'https://idp.example.com/nom'],
        ]]))->assertCreated()
            ->assertJsonPath('config.show_on_login', true)
            ->assertJsonPath('config.default_role', 'editor')
            ->assertJsonPath('config.claims', ['first_name' => 'prenom', 'last_name' => 'https://idp.example.com/nom']);

        // Never an administrator role, never a claim name that is not one.
        foreach (['admin', 'Admin', 'super-admin'] as $role) {
            $this->send($this->admin, 'POST', self::URI, $this->oidc(['domains' => ['third.example'], 'config' => ['default_role' => $role]]))
                ->assertStatus(422)->assertJsonValidationErrors('config.default_role');
        }
        $this->send($this->admin, 'POST', self::URI, $this->oidc(['domains' => ['third.example'], 'config' => ['claims' => ['first_name' => 'a b']]]))
            ->assertStatus(422)->assertJsonValidationErrors('config.claims.first_name');
        $this->send($this->admin, 'POST', self::URI, $this->oidc(['domains' => ['third.example'], 'config' => ['claims' => ['email' => 'x']]]))
            ->assertStatus(422)->assertJsonValidationErrors('config.claims');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function oidc(array $overrides = []): array
    {
        $config = array_filter(($overrides['config'] ?? []) + [
            'issuer' => 'https://idp.example.com',
            'client_id' => 'client-1',
            'client_secret' => 's3cret-value',
        ], fn (mixed $value): bool => $value !== null);

        return ['config' => $config] + $overrides + ['type' => 'oidc', 'name' => 'Okta', 'domains' => ['corp.example']];
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function saml(array $config, array $overrides = []): array
    {
        return $overrides + ['type' => 'saml', 'name' => 'Entra', 'domains' => ['corp.example'], 'config' => $config + [
            'idp_entity_id' => 'https://idp.example.com/saml',
            'idp_sso_url' => 'https://idp.example.com/saml/sso',
        ]];
    }

    private function certificate(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key, 'OpenSSL could not make a key (is OPENSSL_CONF set?)');
        $request = openssl_csr_new(['commonName' => 'idp.example.com'], $key, ['digest_alg' => 'sha256']);
        $this->assertNotFalse($request);
        $this->assertNotTrue($request);
        $certificate = openssl_csr_sign($request, null, $key, 30, ['digest_alg' => 'sha256']);
        $this->assertNotFalse($certificate);
        openssl_x509_export($certificate, $pem);

        return (string) $pem;
    }
}
