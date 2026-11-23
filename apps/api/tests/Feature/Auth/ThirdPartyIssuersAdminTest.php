<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\ThirdPartyIssuer;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use Spatie\Activitylog\Models\Activity;

/**
 * Studio > Fournisseurs d'identité > Jetons tiers: who may declare a trusted
 * token issuer, and what an issuer can never be given.
 */
class ThirdPartyIssuersAdminTest extends AuthTestCase
{
    private const URI = '/api/studio/identity-providers/issuers';

    protected function setUp(): void
    {
        parent::setUp();

        // No DNS from the tests: the names below do not exist.
        config(['supabase-auth.sso.url.allow_private' => false, 'supabase-auth.sso.url.resolve_dns' => false]);
    }

    public function test_an_administrator_declares_the_trusted_issuers(): void
    {
        $admin = $this->makeUser('admin');
        $device = $this->browserLogin($admin);
        $body = $this->body();

        $this->send($device, 'GET', self::URI)->assertOk()
            ->assertJsonCount(0, 'data.issuers')
            ->assertJsonPath('data.meta.algorithms', ['RS256', 'ES256'])
            ->assertJsonPath('data.meta.surfaces', ['rest', 'storage']);

        $created = $this->send($device, 'POST', self::URI, $body)->assertCreated()
            ->assertJsonPath('data.claims', ['sub' => 'sub', 'email' => 'email', 'role' => 'https://example.com/roles'])
            ->assertJsonPath('data.allowed_roles', ['editor'])
            // Opened to nothing until an administrator says so.
            ->assertJsonPath('data.tables', [])
            ->assertJsonPath('data.storage', false)
            ->assertJsonPath('data.enabled', true);
        $id = (string) $created->json('data.id');
        $this->assertSame($admin->id, ThirdPartyIssuer::query()->findOrFail($id)->updated_by);

        $this->send($device, 'PUT', self::URI.'/'.$id, ['enabled' => false, 'name' => 'Auth0 (off)', 'tables' => ['categories'], 'storage' => true] + $body)->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.name', 'Auth0 (off)')
            ->assertJsonPath('data.tables', ['categories'])->assertJsonPath('data.storage', true);
        $this->send($device, 'DELETE', self::URI.'/'.$id)->assertNoContent();
        $this->assertDatabaseMissing('auth_third_party_issuers', ['id' => $id]);

        $this->assertEqualsCanonicalizing(
            ['third_party_issuer.created', 'third_party_issuer.updated', 'third_party_issuer.deleted'],
            Activity::query()->where('log_name', 'security')->where('description', 'studio identity providers')->pluck('event')->all(),
        );
    }

    public function test_an_issuer_is_never_an_administrator_this_application_or_an_internal_address(): void
    {
        $device = $this->browserLogin($this->makeUser('admin'));
        $body = $this->body();

        foreach (['admin', 'Admin', 'super-admin', 'service_role'] as $role) {
            $this->send($device, 'POST', self::URI, ['allowed_roles' => [$role]] + $body)->assertStatus(422)->assertJsonValidationErrors('allowed_roles.0');
        }
        $this->send($device, 'POST', self::URI, ['issuer' => (string) config('supabase-auth.jwt.issuer')] + $body)->assertStatus(422)->assertJsonValidationErrors('issuer');
        $this->send($device, 'POST', self::URI, ['issuer' => 'https://a b.example.com'] + $body)->assertStatus(422)->assertJsonValidationErrors('issuer');
        $this->send($device, 'POST', self::URI, ['jwks_url' => 'https://169.254.169.254/jwks'] + $body)->assertStatus(422)->assertJsonValidationErrors('jwks_url');
        $this->send($device, 'POST', self::URI, ['jwks_url' => 'https://127.0.0.1/jwks'] + $body)->assertStatus(422)->assertJsonValidationErrors('jwks_url');
        $this->send($device, 'POST', self::URI, ['jwks_url' => 'http://keys.example.com/jwks'] + $body)->assertStatus(422)->assertJsonValidationErrors('jwks_url');
        $this->send($device, 'POST', self::URI, ['audiences' => []] + $body)->assertStatus(422)->assertJsonValidationErrors('audiences');
        $this->send($device, 'POST', self::URI, ['claims' => ['sub' => 'a b']] + $body)->assertStatus(422)->assertJsonValidationErrors('claims.sub');
        // Only a table the Data API exposes can be opened.
        $this->send($device, 'POST', self::URI, ['tables' => ['auth_sessions']] + $body)->assertStatus(422)->assertJsonValidationErrors('tables.0');
        $this->assertSame(0, ThirdPartyIssuer::query()->count());

        // An issuer is declared once.
        $this->send($device, 'POST', self::URI, $body)->assertCreated();
        $this->send($device, 'POST', self::URI, $body)->assertStatus(422)->assertJsonValidationErrors('issuer');
    }

    public function test_only_an_administrator_in_a_fresh_interactive_session_declares_an_issuer(): void
    {
        $member = $this->browserLogin($this->makeUser());
        $this->send($member, 'GET', self::URI)->assertStatus(403);
        $this->send($member, 'POST', self::URI, $this->body())->assertStatus(403);

        // Never with a token, whatever its scopes.
        $admin = $this->makeUser('admin');
        $token = ['token' => app(AccessTokens::class)->create($admin, 'all', AccessTokenScopes::ALL, now()->addDay())['plain']];
        $this->send($token, 'GET', self::URI)->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->send($token, 'POST', self::URI, $this->body())->assertStatus(403);

        // A write needs a recent authentication.
        $device = $this->browserLogin($admin);
        $this->travel(10)->minutes();
        $this->send($device, 'POST', self::URI, $this->body())->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->assertSame(0, ThirdPartyIssuer::query()->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return [
            'name' => 'Auth0',
            'issuer' => 'https://tenant.auth0.example.com/',
            'jwks_url' => 'https://tenant.auth0.example.com/.well-known/jwks.json',
            'audiences' => ['https://api.example.com'],
            'claims' => ['role' => 'https://example.com/roles'],
            'allowed_roles' => ['editor'],
        ];
    }
}
