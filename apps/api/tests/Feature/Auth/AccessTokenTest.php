<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\AccessToken;
use App\Models\Category;
use App\Models\Impersonation;
use App\Models\User;
use App\Notifications\UserSpecificNotification;
use App\Services\ResetPasswordService;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Auth\Models\AuthSession;

/**
 * Scoped personal access tokens (`sl_pat_…`): creation and management, and the
 * enforcement of expiry, revocation, scopes (per brick), table / bucket
 * restrictions, address allowlist, administrator scopes, blocked owners, rate
 * limit and the owner's own rights (RLS, policies).
 */
class AccessTokenTest extends AuthTestCase
{
    private const URL = '/api/access-tokens';

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    /**
     * @param  list<string>  $scopes
     * @param  array{tables?: list<string>, buckets?: list<string>, ips?: list<string>, days?: int}  $options
     * @return array{token: AccessToken, plain: string}
     */
    private function issue(User $owner, array $scopes, array $options = []): array
    {
        return $this->app->make(AccessTokens::class)->create($owner, 'script', $scopes, now()->addDays($options['days'] ?? 30), $options['tables'] ?? null, $options['buckets'] ?? null, $options['ips'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function viaToken(string $plain, string $method, string $uri, array $data = [])
    {
        $device = $this->tokenDevice($plain);

        return $this->send($device, $method, $uri, $data);
    }

    /**
     * The `error` (or `required_scope`) of a refusal, whatever the brick's own
     * error shape (the GraphQL one carries it in the details).
     */
    private function errorOf(TestResponse $response, string $key = 'error'): ?string
    {
        $direct = $response->json($key);

        if (is_string($direct)) {
            return $direct;
        }

        $details = json_decode((string) $response->json('errors.0.extensions.details'), true);

        return is_array($details) && is_string($details[$key] ?? null) ? $details[$key] : null;
    }

    public function test_creation_shows_the_token_once_and_stores_only_its_hash(): void
    {
        $user = $this->makeUser('user');
        $this->device = $this->browserLogin($user);

        $response = $this->send($this->device, 'POST', self::URL, [
            'name' => 'Backup script',
            'expires_at' => now()->addDays(90)->toIso8601String(),
            'scopes' => ['rest:read', 'storage:read'],
            'tables' => ['categories'],
            'buckets' => ['public-files'],
            'ip_allowlist' => ['203.0.113.0/24', '2001:db8::1'],
        ])->assertCreated();

        $plain = $response->json('data.token');
        $this->assertStringStartsWith('sl_pat_', $plain);
        $this->assertGreaterThanOrEqual(47, strlen($plain));

        $row = AccessToken::query()->firstOrFail();
        $this->assertSame(hash('sha256', $plain), $row->token_hash);
        $this->assertStringNotContainsString($plain, json_encode($row->getAttributes()));
        $this->assertSame(substr($plain, 0, 12), $row->prefix);
        $this->assertSame($user->id, $row->user_id);

        $list = $this->send($this->device, 'GET', self::URL)->assertOk();
        $this->assertStringNotContainsString($plain, $list->getContent());
        $this->assertSame('active', $list->json('data.0.status'));
        $this->assertSame(['categories'], $list->json('data.0.tables'));

        $this->assertTrue(Activity::query()->where('event', 'access_token.created')->where('causer_id', $user->id)->exists());
        foreach (Activity::query()->where('log_name', 'security')->get() as $activity) {
            $this->assertStringNotContainsString($plain, json_encode($activity->properties));
        }
        Notification::assertSentTo($user, UserSpecificNotification::class);
    }

    public function test_creation_is_validated(): void
    {
        $user = $this->makeUser('user');
        $this->device = $this->browserLogin($user);
        $ok = ['name' => 'x1', 'expires_at' => now()->addDays(10)->toIso8601String(), 'scopes' => ['rest:read']];

        $this->send($this->device, 'POST', self::URL, ['expires_at' => null] + $ok)->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->send($this->device, 'POST', self::URL, ['expires_at' => now()->addDays(400)->toIso8601String()] + $ok)->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->send($this->device, 'POST', self::URL, ['expires_at' => now()->subDay()->toIso8601String()] + $ok)->assertStatus(422);
        $this->send($this->device, 'POST', self::URL, ['scopes' => []] + $ok)->assertStatus(422)->assertJsonValidationErrors('scopes');
        $this->send($this->device, 'POST', self::URL, ['scopes' => ['everything']] + $ok)->assertStatus(422);
        $this->send($this->device, 'POST', self::URL, ['scopes' => ['studio:read']] + $ok)->assertStatus(422)->assertJsonValidationErrors('scopes');
        $this->send($this->device, 'POST', self::URL, ['ip_allowlist' => ['not-an-ip']] + $ok)->assertStatus(422);
        $this->send($this->device, 'POST', self::URL, ['ip_allowlist' => ['10.0.0.0/40']] + $ok)->assertStatus(422);
        $this->send($this->device, 'POST', self::URL, ['buckets' => ['b']] + $ok)->assertStatus(422)->assertJsonValidationErrors('buckets');
        $this->send($this->device, 'POST', self::URL, ['tables' => ['bad name;']] + $ok)->assertStatus(422);
        $this->assertSame(0, AccessToken::query()->count());

        $this->send($this->device, 'POST', self::URL, ['expires_at' => now()->addDays(364)->toIso8601String()] + $ok)->assertCreated();
    }

    public function test_creation_needs_a_recent_authentication(): void
    {
        $user = $this->makeUser('user');
        $this->device = $this->browserLogin($user);
        $this->travel(10)->minutes();

        $this->send($this->device, 'POST', self::URL, ['name' => 'late', 'expires_at' => now()->addDays(10)->toIso8601String(), 'scopes' => ['rest:read']])
            ->assertStatus(403)->assertJsonPath('reauthentication_required', true);
    }

    public function test_an_administrator_may_grant_studio_scopes_and_a_user_may_not(): void
    {
        $admin = $this->makeUser('admin');
        $this->device = $this->browserLogin($admin);

        $this->send($this->device, 'GET', self::URL.'/scopes')->assertOk()->assertJsonFragment(['studio:write']);
        $this->send($this->device, 'POST', self::URL, ['name' => 'ops', 'expires_at' => now()->addDays(10)->toIso8601String(), 'scopes' => ['studio:read']])->assertCreated();

        $user = $this->makeUser('user');
        $device = $this->browserLogin($user);
        $scopes = $this->send($device, 'GET', self::URL.'/scopes')->assertOk()->json('data.scopes');
        $this->assertNotContains('studio:read', $scopes);
        $this->assertContains('rest:read', $scopes);
    }

    public function test_a_valid_token_authenticates_its_owner_and_records_its_use(): void
    {
        $user = $this->makeUser('user');
        $issued = $this->issue($user, ['rest:read']);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
        $this->viaToken($issued['plain'], 'GET', 'rest/v1/categories')->assertOk();

        $token = $issued['token']->refresh();
        $this->assertNotNull($token->last_used_at);
        $this->assertSame('198.51.100.7', $token->last_used_ip);
    }

    public function test_unknown_revoked_and_expired_tokens_are_refused(): void
    {
        $user = $this->makeUser('user');

        $this->viaToken('sl_pat_'.str_repeat('a', 40), 'GET', 'rest/v1/categories')->assertStatus(401)->assertJsonPath('error', 'invalid_token');

        $revoked = $this->issue($user, ['rest:read']);
        $this->app->make(AccessTokens::class)->revoke($revoked['token']);
        $this->viaToken($revoked['plain'], 'GET', 'rest/v1/categories')->assertStatus(401)->assertJsonPath('error', 'invalid_token');

        $expiring = $this->issue($user, ['rest:read'], ['days' => 2]);
        $this->viaToken($expiring['plain'], 'GET', 'rest/v1/categories')->assertOk();
        $this->travel(3)->days();
        $this->viaToken($expiring['plain'], 'GET', 'rest/v1/categories')->assertStatus(401)->assertJsonPath('error', 'token_expired');
    }

    public function test_the_owner_revokes_a_token_and_cannot_touch_another_ones(): void
    {
        $user = $this->makeUser('user');
        $other = $this->makeUser('user');
        $mine = $this->issue($user, ['rest:read']);
        $theirs = $this->issue($other, ['rest:read']);
        $this->device = $this->browserLogin($user);

        $this->send($this->device, 'DELETE', self::URL.'/'.$theirs['token']->id)->assertNotFound();
        $this->assertNull($theirs['token']->refresh()->revoked_at);

        $this->send($this->device, 'DELETE', self::URL.'/'.$mine['token']->id)->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->viaToken($mine['plain'], 'GET', 'rest/v1/categories')->assertStatus(401);
        $this->assertTrue(Activity::query()->where('event', 'access_token.revoked')->exists());
    }

    public function test_an_administrator_sees_and_revokes_the_tokens_of_a_user(): void
    {
        $user = $this->makeUser('user');
        $issued = $this->issue($user, ['rest:read']);
        $admin = $this->makeUser('admin');
        $this->device = $this->browserLogin($admin);

        $list = $this->send($this->device, 'GET', '/api/users/'.$user->slug.'/access-tokens')->assertOk();
        $this->assertSame($issued['token']->id, $list->json('data.0.id'));
        $this->assertStringNotContainsString($issued['plain'], $list->getContent());

        $this->send($this->device, 'DELETE', '/api/users/'.$user->slug.'/access-tokens/'.$issued['token']->id)->assertOk();
        $this->viaToken($issued['plain'], 'GET', 'rest/v1/categories')->assertStatus(401);

        $device = $this->browserLogin($user);
        $this->send($device, 'GET', '/api/users/'.$admin->slug.'/access-tokens')->assertForbidden();
    }

    public function test_scopes_are_enforced_on_every_brick(): void
    {
        $user = $this->makeUser('user');
        $none = $this->issue($user, ['realtime'])['plain'];

        $matrix = [
            ['GET', 'rest/v1/categories', 'rest:read'],
            ['POST', 'rest/v1/categories', 'rest:write'],
            ['GET', 'storage/v1/bucket/nope', 'storage:read'],
            ['POST', 'storage/v1/bucket', 'storage:write'],
            ['POST', 'graphql/v1', 'graphql'],
            ['GET', 'sync/v1/pull', 'sync'],
            ['GET', 'api/payments', 'payments:read'],
            ['POST', 'api/payments', 'payments:write'],
            ['GET', 'api/files/user-files', 'storage:read'],
        ];

        foreach ($matrix as [$method, $uri, $scope]) {
            $refused = $this->viaToken($none, $method, $uri);
            $this->assertSame('insufficient_scope', $this->errorOf($refused), "$method $uri (".$refused->status().')');
            $this->assertSame($scope, $this->errorOf($refused, 'required_scope'));

            $granted = $this->issue($user, [$scope])['plain'];
            $response = $this->viaToken($granted, $method, $uri);
            $this->assertNotSame('insufficient_scope', $this->errorOf($response), "$method $uri with $scope");
        }

        $this->viaToken($this->issue($user, ['rest:read'])['plain'], 'POST', 'realtime/v1/broadcast', [])->assertStatus(403)->assertJsonPath('required_scope', 'realtime')->assertJsonPath('error', 'insufficient_scope');
    }

    public function test_a_read_scope_does_not_allow_writes(): void
    {
        $user = $this->makeUser('user');
        $token = $this->issue($user, ['rest:read', 'storage:read', 'payments:read'])['plain'];

        $this->viaToken($token, 'POST', 'rest/v1/categories', ['name' => 'x'])->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($token, 'DELETE', 'rest/v1/categories?id=eq.1')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($token, 'POST', 'api/payments', [])->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($token, 'DELETE', 'storage/v1/bucket/b')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
    }

    public function test_studio_writes_that_amount_to_ddl_or_exfiltration_refuse_every_token(): void
    {
        $admin = $this->makeUser('admin');
        $token = $this->issue($admin, AccessTokenScopes::ALL)['plain'];

        foreach ([
            ['POST', 'api/studio/policies'],
            ['PUT', 'api/studio/policies/categories/rls'],
            ['DELETE', 'api/studio/policies/categories/owner_only'],
            ['POST', 'api/studio/schema/tables'],
            ['POST', 'api/studio/schema/tables/categories/columns'],
            ['DELETE', 'api/studio/schema/tables/categories/columns/name'],
            ['POST', 'api/studio/schema/tables/categories/foreign-keys'],
            ['POST', 'api/studio/database/remotes'],
            ['POST', 'api/studio/log-drains'],
            ['POST', 'api/studio/alerts/channels'],
        ] as [$method, $uri]) {
            $refused = $this->viaToken($token, $method, $uri, []);
            $this->assertSame('insufficient_scope', $refused->json('error'), "$method $uri (".$refused->status().')');
        }

        $this->assertNotSame('insufficient_scope', $this->viaToken($token, 'GET', 'api/studio/policies')->json('error'));
    }

    public function test_a_token_is_refused_on_routes_that_are_not_mapped(): void
    {
        $user = $this->makeUser('user');
        $token = $this->issue($user, AccessTokenScopes::ALL)['plain'];

        foreach ([['GET', 'api/users'], ['GET', self::URL], ['POST', self::URL], ['GET', 'auth/v1/user']] as [$method, $uri]) {
            $refused = $this->viaToken($token, $method, $uri);
            $this->assertSame('insufficient_scope', $refused->json('error'), "$method $uri (".$refused->status().')');
        }
    }

    public function test_table_restriction_applies_to_the_data_api_and_refuses_unbounded_calls(): void
    {
        $user = $this->makeUser('user');
        $token = $this->issue($user, ['rest:read', 'graphql', 'sync'], ['tables' => ['categories']])['plain'];

        $this->viaToken($token, 'GET', 'rest/v1/categories')->assertOk();
        $this->viaToken($token, 'GET', 'rest/v1/countries')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($token, 'POST', 'rest/v1/rpc/anything')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($token, 'POST', 'graphql/v1', ['query' => '{ __typename }'])->assertStatus(403);
        $this->viaToken($token, 'GET', 'sync/v1/pull')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');

        $free = $this->issue($user, ['rest:read'])['plain'];
        $this->assertNotSame('insufficient_scope', $this->viaToken($free, 'GET', 'rest/v1/countries')->json('error'));
    }

    public function test_bucket_restriction_applies_to_storage(): void
    {
        $user = $this->makeUser('user');
        $token = $this->issue($user, ['storage:read', 'storage:write'], ['buckets' => ['allowed']])['plain'];

        $this->assertNotSame('insufficient_scope', $this->viaToken($token, 'GET', 'storage/v1/bucket/allowed')->json('error'));
        $this->assertNotSame('insufficient_scope', $this->viaToken($token, 'POST', 'storage/v1/object/list/allowed', ['prefix' => ''])->json('error'));
        $this->viaToken($token, 'GET', 'storage/v1/bucket/other')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($token, 'POST', 'storage/v1/object/list/other', ['prefix' => ''])->assertStatus(403);
        $this->viaToken($token, 'GET', 'storage/v1/bucket')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($token, 'POST', 'storage/v1/object/copy', ['bucketId' => 'allowed', 'sourceKey' => 'a', 'destinationBucket' => 'other', 'destinationKey' => 'b'])->assertStatus(403);
        $this->viaToken($token, 'GET', 'api/files/user-files')->assertStatus(403);
    }

    public function test_the_address_allowlist_is_enforced(): void
    {
        $user = $this->makeUser('user');
        $token = $this->issue($user, ['rest:read'], ['ips' => ['203.0.113.0/24', '2001:db8::/32']])['plain'];

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50']);
        $this->viaToken($token, 'GET', 'rest/v1/categories')->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1']);
        $this->viaToken($token, 'GET', 'rest/v1/categories')->assertStatus(403)->assertJsonPath('error', 'ip_not_allowed');

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::99']);
        $this->viaToken($token, 'GET', 'rest/v1/categories')->assertOk();
    }

    public function test_administrator_scopes_need_an_administrator_owner(): void
    {
        $admin = $this->makeUser('admin');
        $token = $this->issue($admin, ['studio:read', 'studio:write'])['plain'];

        $this->viaToken($token, 'GET', 'api/studio/features')->assertOk();
        $this->viaToken($this->issue($admin, ['rest:read'])['plain'], 'GET', 'rest/v1/admin/tables')->assertStatus(403)->assertJsonPath('required_scope', 'studio:read');

        $admin->syncRoles(['user']);
        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->viaToken($token, 'GET', 'api/studio/features')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');

        $user = $this->makeUser('user');
        $forced = $this->issue($user, ['studio:read', 'studio:write'])['plain'];
        $this->viaToken($forced, 'GET', 'api/studio/features')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($forced, 'POST', 'api/studio/vault', ['name' => 'a.b', 'value' => 'v'])->assertStatus(403);
    }

    public function test_a_blocked_owner_loses_the_token(): void
    {
        $user = $this->makeUser('user');
        $token = $this->issue($user, ['rest:read'])['plain'];

        $this->viaToken($token, 'GET', 'rest/v1/categories')->assertOk();
        User::query()->whereKey($user->id)->toBase()->update(['is_blocked' => true]);

        $this->viaToken($token, 'GET', 'rest/v1/categories')->assertStatus(403)->assertJsonPath('error', 'user_blocked');
    }

    public function test_a_token_never_exceeds_the_rights_of_its_owner(): void
    {
        Role::findOrCreate('admin', 'api');
        $user = $this->makeUser('user');
        $token = $this->issue($user, ['rest:read', 'rest:write'])['plain'];
        $before = Role::query()->count();

        $this->viaToken($token, 'POST', 'rest/v1/roles', ['name' => 'root', 'guard_name' => 'api'])->assertStatus(403);
        $this->viaToken($token, 'DELETE', 'rest/v1/roles?name=eq.admin')->assertStatus(403);
        $this->assertSame($before, Role::query()->count());

        $admin = $this->makeUser('admin');
        $adminToken = $this->issue($admin, ['rest:write'])['plain'];
        $this->viaToken($adminToken, 'POST', 'rest/v1/categories', ['name' => 'Made by token', 'display_name' => 'Made by token'])->assertSuccessful();
        $this->assertTrue(Category::query()->where('name', 'Made by token')->exists());
    }

    public function test_every_token_has_its_own_rate_limit(): void
    {
        config(['access-tokens.rate_limit' => 3]);
        $user = $this->makeUser('user');
        $one = $this->issue($user, ['rest:read'])['plain'];
        $two = $this->issue($user, ['rest:read'])['plain'];

        for ($i = 0; $i < 3; $i++) {
            $this->viaToken($one, 'GET', 'rest/v1/categories')->assertOk();
        }
        $this->viaToken($one, 'GET', 'rest/v1/categories')->assertStatus(429)->assertJsonPath('error', 'rate_limited')->assertHeader('Retry-After');
        $this->viaToken($two, 'GET', 'rest/v1/categories')->assertOk();
    }

    public function test_a_view_as_session_cannot_create_or_revoke_tokens(): void
    {
        $admin = $this->makeUser('admin');
        $member = $this->makeUser('user');
        $existing = $this->issue($member, ['rest:read']);
        $browser = $this->browserLogin($admin);

        $this->send($browser, 'POST', '/api/studio/impersonation', ['user_id' => $member->id, 'reason' => 'Reproduire le ticket support 4521'])->assertCreated();

        $this->send($browser, 'POST', self::URL, ['name' => 'minted', 'expires_at' => now()->addDays(10)->toIso8601String(), 'scopes' => ['rest:read']])
            ->assertStatus(403);
        $this->send($browser, 'DELETE', self::URL.'/'.$existing['token']->id)->assertStatus(403);
        $this->assertSame(1, AccessToken::query()->count());
        $this->assertNull($existing['token']->refresh()->revoked_at);
    }

    public function test_a_token_cannot_start_or_reach_an_impersonation(): void
    {
        $admin = $this->makeUser('admin');
        $member = $this->makeUser('user');
        $token = $this->issue($admin, AccessTokenScopes::ALL)['plain'];

        $this->viaToken($token, 'POST', 'api/studio/impersonation', ['user_id' => $member->id, 'reason' => 'Reproduire le ticket support 4521'])
            ->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($token, 'GET', 'api/studio/impersonation')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($token, 'DELETE', 'api/studio/impersonation')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->assertSame(0, Impersonation::query()->count());
    }

    public function test_encoded_and_odd_paths_never_reach_a_route_the_scope_did_not_see(): void
    {
        $admin = $this->makeUser('admin');
        $token = $this->issue($admin, ['rest:read', 'storage:read', 'payments:read'])['plain'];

        foreach (['api/%73tudio/vault', 'api/%2Fstudio/vault', 'api/%252573tudio/vault', 'api//studio/vault', 'api/Studio/vault', 'api/studio/%2e%2e/studio/vault', 'rest/v1/%61dmin/tables', 'rest/v1/%2561dmin/tables', 'rest//v1/admin/tables', 'api/studio/%69mpersonation'] as $uri) {
            $response = $this->viaToken($token, 'GET', $uri);
            $this->assertNotSame(200, $response->status(), $uri);
            $this->assertNotSame('ok', $response->json('status'), $uri);
            $this->assertArrayNotHasKey('secrets', (array) $response->json('data'), $uri);
        }

        $this->viaToken($token, 'GET', 'api/%73tudio/vault')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($token, 'GET', 'rest/v1/%61dmin/tables')->assertStatus(403);
        $this->viaToken($token, 'GET', 'api/studio/features')->assertStatus(403)->assertJsonPath('required_scope', 'studio:read');
    }

    public function test_the_scope_follows_the_matched_route_for_studio_and_impersonation(): void
    {
        $admin = $this->makeUser('admin');
        $studio = $this->issue($admin, ['studio:read', 'studio:write'])['plain'];

        $this->viaToken($studio, 'GET', 'api/studio/features')->assertOk();
        $this->viaToken($studio, 'GET', 'api/studio/impersonation')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($studio, 'POST', 'api/studio/impersonation', ['user_id' => 1, 'reason' => 'x'])->assertStatus(403);
        $this->viaToken($studio, 'DELETE', 'api/studio/impersonation')->assertStatus(403);
    }

    public function test_an_unclassified_route_is_refused_to_tokens(): void
    {
        Route::middleware(['api', 'auth:sanctum'])->get('/api/_unclassified', fn () => response()->json(['ok' => true]));
        $user = $this->makeUser('user');
        $token = $this->issue($user, AccessTokenScopes::ALL)['plain'];

        $this->viaToken($token, 'GET', 'api/_unclassified')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
    }

    public function test_the_table_comes_from_the_decoded_route_parameter(): void
    {
        $user = $this->makeUser('user');
        $token = $this->issue($user, ['rest:read'], ['tables' => ['categories']])['plain'];

        $this->viaToken($token, 'GET', 'rest/v1/categories')->assertOk();
        $this->viaToken($token, 'GET', 'rest/v1/%63ategories')->assertOk();
        $this->viaToken($token, 'GET', 'rest/v1/countries')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
    }

    public function test_existing_jwt_tokens_still_work(): void
    {
        $user = $this->makeUser('user');
        $login = $this->tokenLogin($user);
        $device = $this->tokenDevice($login['token']);

        $this->send($device, 'GET', self::URL.'/scopes')->assertOk();
        $this->send($device, 'GET', 'rest/v1/categories')->assertOk();
    }

    public function test_a_token_never_passes_the_recent_authentication_even_with_a_stateful_origin_and_a_session_cookie(): void
    {
        $admin = $this->makeUser('admin');
        $plain = $this->issue($admin, ['studio:write'])['plain'];

        $device = ['jar' => []];
        $this->send($device, 'GET', '/api/csrf-cookie')->assertNoContent();
        $xsrf = urldecode((string) ($device['jar']['XSRF-TOKEN'] ?? ''));
        $this->assertNotSame('', $xsrf);

        $sessions = AuthSession::query()->count();
        $activities = Activity::query()->where('event', 'login')->count();

        $response = $this->send($device, 'POST', 'api/studio/sms/test', [], ['Authorization' => 'Bearer '.$plain, 'X-XSRF-TOKEN' => $xsrf]);

        $response->assertStatus(403)->assertJsonPath('error', 'reauth_required')->assertJsonPath('reauthentication_required', true);
        $this->assertStringContainsString('jeton', (string) $response->json('message'));
        $this->assertSame($sessions, AuthSession::query()->count());
        $this->assertSame($activities, Activity::query()->where('event', 'login')->count());
    }

    public function test_a_token_request_carrying_a_session_cookie_is_token_only(): void
    {
        $owner = $this->makeUser('user');
        $other = $this->makeUser('user');
        $plain = $this->issue($owner, ['rest:read'])['plain'];

        $device = $this->browserLogin($other);
        $rows = AuthSession::query()->count();
        $seen = AuthSession::query()->where('user_id', $other->id)->value('updated_at');
        $this->travel(5)->minutes();

        $this->send($device, 'GET', 'rest/v1/categories', [], ['Authorization' => 'Bearer '.$plain])->assertOk();

        $this->assertSame($rows, AuthSession::query()->count());
        $this->assertSame(0, AuthSession::query()->where('user_id', $owner->id)->count());
        $this->assertEquals($seen, AuthSession::query()->where('user_id', $other->id)->value('updated_at'));
    }

    public function test_the_sensitive_studio_routes_never_accept_a_token(): void
    {
        $admin = $this->makeUser('admin');
        $token = $this->issue($admin, AccessTokenScopes::ALL)['plain'];

        $never = [
            ['POST', 'api/studio/sql'],
            ['GET', 'api/studio/vault'],
            ['POST', 'api/studio/vault/some.secret/reveal'],
            ['DELETE', 'api/studio/vault/some.secret'],
            ['POST', 'api/backup/archives/backup.zip/link'],
            ['GET', 'api/backup/archives/backup.zip/download'],
            ['POST', 'api/studio/database/restore'],
            ['POST', 'api/studio/impersonation'],
            ['GET', 'api/access-tokens'],
            ['POST', 'api/access-tokens'],
            ['POST', 'api/studio/email-templates/auth.welcome/fr/test'],
            ['PUT', 'api/studio/platform-settings'],
            ['PUT', 'api/studio/maintenance'],
            ['PUT', 'api/studio/features/realtime'],
        ];

        foreach ($never as [$method, $uri]) {
            $response = $this->viaToken($token, $method, $uri);
            $this->assertSame(403, $response->status(), "$method $uri");
            $this->assertSame('insufficient_scope', $response->json('error'), "$method $uri");
            $this->assertNull($response->json('required_scope'), "$method $uri");
        }

        foreach (['api/studio/features', 'api/studio/maintenance', 'api/studio/platform-settings'] as $uri) {
            $this->assertNotSame('insufficient_scope', $this->viaToken($this->issue($admin, ['studio:read'])['plain'], 'GET', $uri)->json('error'), $uri);
        }
    }

    /**
     * @return array<string, array{0: list<string>, 1: string, 2: bool}>
     */
    public static function embedProvider(): array
    {
        return [
            'no embed' => [['users'], '*', true],
            'embed outside the list' => [['users'], '*,roles(*)', false],
            'embed inside the list' => [['users', 'roles'], '*,roles(name)', true],
            'alias of an outside table' => [['users'], 'r:roles(name)', false],
            'alias of an allowed table' => [['users', 'roles'], 'r:roles(name)', true],
            'nested embed outside the list' => [['users', 'roles'], '*,roles(name,permissions(*))', false],
            'nested embed inside the list' => [['users', 'roles', 'permissions'], '*,roles(name,permissions(*))', true],
            'unknown relation' => [['users'], '*,secrets(*)', false],
            // A hint names the relation really followed: an unknown one is refused,
            // a real one is judged by the table it leads to.
            'hint to an unknown relation' => [['users', 'roles'], '*,roles!fk(*)', false],
            'hint to an allowed relation' => [['users', 'roles'], '*,roles!roles(*)', true],
            'hint to a table outside the token' => [['users'], '*,roles!roles(*)', false],
            'broken select' => [['users', 'roles'], '*,roles(', false],
        ];
    }

    /**
     * @param  list<string>  $tables
     */
    #[DataProvider('embedProvider')]
    public function test_embedded_relations_stay_inside_the_tables_of_the_token(array $tables, string $select, bool $allowed): void
    {
        $user = $this->makeUser('user');
        $token = $this->issue($user, ['rest:read', 'rest:write'], ['tables' => $tables])['plain'];

        $read = $this->viaToken($token, 'GET', 'rest/v1/users?select='.rawurlencode($select));
        $this->assertSame($allowed, $this->errorOf($read) !== 'insufficient_scope', 'GET '.$select);

        $write = $this->viaToken($token, 'PATCH', 'rest/v1/users?id=eq.0&select='.rawurlencode($select), []);
        $this->assertSame($allowed, $this->errorOf($write) !== 'insufficient_scope', 'PATCH '.$select);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function methodEmbedProvider(): array
    {
        return [
            'save' => ['save(id)'],
            'touch' => ['touch(id)'],
            'push' => ['push(id)'],
            'a method as the hint' => ['roles!save(*)'],
            'a method under a relation' => ['roles(name,touch(id))'],
        ];
    }

    /**
     * `select=save(id)`: the name of an embed is a relation the model
     * declares, never any method it has. This check runs before the Data
     * API opens its transaction: a row written here would stay.
     */
    #[DataProvider('methodEmbedProvider')]
    public function test_an_embed_of_a_token_restricted_to_tables_never_calls_a_method_of_the_model(string $select): void
    {
        $user = $this->makeUser('user');
        $token = $this->issue($user, ['rest:read', 'rest:write'], ['tables' => ['users', 'roles']])['plain'];
        $users = User::query()->count();
        $roles = Role::query()->count();
        $stamps = User::query()->orderBy('id')->pluck('updated_at', 'id')->map(fn ($value): string => (string) $value)->all();

        $calls = [];
        foreach ([User::class, Role::class] as $model) {
            foreach (['saving', 'deleting'] as $event) {
                $model::{$event}(function ($instance) use (&$calls, $event): void {
                    if (! $instance->exists) {
                        $calls[] = $instance::class.' '.$event;
                    }
                });
            }
        }

        try {
            foreach (['GET' => 'rest/v1/users?select=', 'PATCH' => 'rest/v1/users?id=eq.0&select='] as $method => $uri) {
                $response = $this->viaToken($token, $method, $uri.rawurlencode($select), []);
                $this->assertContains($response->status(), [400, 403], $method.' '.$select);
            }
        } finally {
            User::flushEventListeners();
            Role::flushEventListeners();
        }

        $this->assertSame([], $calls, 'no method of the model ran');
        $this->assertSame($users, User::query()->count());
        $this->assertSame($roles, Role::query()->count());
        $this->assertSame($stamps, User::query()->orderBy('id')->pluck('updated_at', 'id')->map(fn ($value): string => (string) $value)->all());
    }

    public function test_the_rpc_is_mapped_to_its_table_and_graphql_is_refused_to_a_token_restricted_to_tables(): void
    {
        $user = $this->makeUser('user');
        $token = $this->issue($user, ['rest:write', 'graphql'], ['tables' => ['categories']])['plain'];

        $this->assertNotSame('insufficient_scope', $this->viaToken($token, 'POST', 'rest/v1/rpc/match_categories', [])->json('error'));
        $this->viaToken($token, 'POST', 'rest/v1/rpc/match_countries', [])->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($token, 'POST', 'rest/v1/rpc/unknown_function', [])->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->viaToken($token, 'POST', 'rest/v1/rpc/match_categories?select='.rawurlencode('*,x(*)'), [])->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->assertSame('insufficient_scope', $this->errorOf($this->viaToken($token, 'POST', 'graphql/v1', ['query' => '{ __typename }'])));

        $free = $this->issue($user, ['graphql'])['plain'];
        $this->assertNotSame('insufficient_scope', $this->errorOf($this->viaToken($free, 'POST', 'graphql/v1', ['query' => '{ __typename }'])));
    }

    /**
     * @return array{User, string}
     */
    private function ownerWithToken(): array
    {
        $user = $this->makeUser('user');

        return [$user, $this->issue($user, ['rest:read'])['plain']];
    }

    private function assertRevoked(User $user, string $plain, string $reason): void
    {
        $row = AccessToken::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertNotNull($row->revoked_at);
        $this->assertSame($reason, $row->revoked_reason);
        $this->viaToken($plain, 'GET', 'rest/v1/categories')->assertStatus(401);
        $this->assertRevocationNotices($user, 1);
    }

    private function assertRevocationNotices(User $user, int $times): void
    {
        $this->assertSame($times, Notification::sent($user, UserSpecificNotification::class)->filter(fn (UserSpecificNotification $n): bool => ($n->payloadData['notification_type'] ?? null) === 'access_tokens_revoked')->count());
    }

    public function test_a_password_reset_revokes_the_tokens(): void
    {
        [$user, $plain] = $this->ownerWithToken();

        $this->app->make(ResetPasswordService::class)->updateUserPassword($user, 'Brand-N3w-P@ssword');

        $this->assertRevoked($user, $plain, 'password_changed');
    }

    public function test_any_password_change_revokes_the_tokens_once(): void
    {
        [$user, $plain] = $this->ownerWithToken();
        $second = $this->issue($user, ['rest:read'])['plain'];

        $user->forceFill(['password' => Hash::make('An0ther-P@ssword!')])->save();

        $this->assertSame(2, AccessToken::query()->where('user_id', $user->id)->whereNotNull('revoked_at')->count());
        $this->viaToken($second, 'GET', 'rest/v1/categories')->assertStatus(401);
        $this->assertRevocationNotices($user, 1);
        $this->assertSame('password_changed', AccessToken::query()->where('user_id', $user->id)->firstOrFail()->revoked_reason);
        $this->viaToken($plain, 'GET', 'rest/v1/categories')->assertStatus(401);
    }

    public function test_changing_the_password_through_the_endpoint_revokes_the_tokens(): void
    {
        [$user, $plain] = $this->ownerWithToken();
        $device = $this->browserLogin($user);

        $this->send($device, 'POST', '/api/reset-password', [
            'current_password' => self::PASSWORD,
            'password' => 'Fr3sh-P@ssword-ok',
            'password_confirmation' => 'Fr3sh-P@ssword-ok',
        ])->assertSuccessful();

        $this->assertNotNull(AccessToken::query()->where('user_id', $user->id)->firstOrFail()->revoked_at);
        $this->viaToken($plain, 'GET', 'rest/v1/categories')->assertStatus(401);
    }

    public function test_an_administrator_revoking_all_the_sessions_revokes_the_tokens(): void
    {
        [$user, $plain] = $this->ownerWithToken();
        $this->browserLogin($user);
        $admin = $this->browserLogin($this->makeUser('admin'));

        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$user->id}/sessions")->assertOk();

        $this->assertRevoked($user, $plain, 'sessions_revoked');
    }

    public function test_an_administrator_resetting_the_factors_revokes_the_tokens(): void
    {
        [$user, $plain] = $this->ownerWithToken();
        $admin = $this->browserLogin($this->makeUser('admin'));

        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$user->id}/factors")->assertSuccessful();

        $this->assertRevoked($user, $plain, 'factors_reset');
    }

    public function test_a_ban_revokes_the_tokens(): void
    {
        [$user, $plain] = $this->ownerWithToken();
        $admin = $this->browserLogin($this->makeUser('admin'));

        $this->send($admin, 'POST', "/auth/v1/admin/users/{$user->id}/ban", ['duration' => '1h'])->assertOk();

        $this->assertNotNull(AccessToken::query()->where('user_id', $user->id)->firstOrFail()->revoked_at);
        $this->assertSame('blocked', AccessToken::query()->where('user_id', $user->id)->firstOrFail()->revoked_reason);
        $this->viaToken($plain, 'GET', 'rest/v1/categories')->assertStatus(401);
    }

    public function test_blocking_the_account_revokes_the_tokens(): void
    {
        [$user, $plain] = $this->ownerWithToken();
        $admin = $this->browserLogin($this->makeUser('admin'));

        $this->send($admin, 'POST', "/api/users/{$user->slug}/block")->assertSuccessful();

        $this->assertNotNull(AccessToken::query()->where('user_id', $user->id)->firstOrFail()->revoked_at);
        $this->assertSame('blocked', AccessToken::query()->where('user_id', $user->id)->firstOrFail()->revoked_reason);
        $this->viaToken($plain, 'GET', 'rest/v1/categories')->assertStatus(401);
    }

    public function test_deleting_the_account_removes_the_tokens(): void
    {
        [$user, $plain] = $this->ownerWithToken();

        $user->delete();

        $this->assertSame(0, AccessToken::query()->count());
        $this->viaToken($plain, 'GET', 'rest/v1/categories')->assertStatus(401);
    }

    public function test_an_account_without_tokens_gets_no_notice(): void
    {
        $user = $this->makeUser('user');

        $this->assertSame(0, $this->app->make(AccessTokens::class)->revokeAllFor($user, 'password_changed'));
        Notification::assertNothingSentTo($user);
    }
}
