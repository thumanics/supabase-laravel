<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectApiKey;
use App\Platform\ProjectApiKeys;
use App\Projects\ProjectRegistry;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > API keys: the keys of the project the request is served for. In
 * single mode there is no project, so nothing to list and nothing to create.
 */
class ApiKeysTest extends AuthTestCase
{
    private const URL = '/api/studio/api-keys';

    public function test_single_mode_shows_an_explanatory_empty_state_and_the_urls(): void
    {
        $device = $this->browserLogin($this->makeUser('admin'));

        $this->send($device, 'GET', self::URL)->assertOk()
            ->assertJsonPath('data.keys', [])
            ->assertJsonPath('data.meta.available', false)
            ->assertJsonPath('data.meta.reason', 'single_mode')
            ->assertJsonPath('data.meta.api_url', rtrim((string) config('app.url'), '/'))
            ->assertJsonPath('data.meta.jwks_url', rtrim((string) config('app.url'), '/').'/auth/v1/.well-known/jwks.json');

        $this->send($device, 'POST', self::URL, ['name' => 'web', 'kind' => 'publishable'])
            ->assertStatus(409)->assertJsonPath('code', 'api_keys_unavailable');
        $this->send($device, 'DELETE', self::URL.'/1')->assertStatus(409);
    }

    public function test_an_administrator_creates_lists_and_revokes_the_keys_of_the_project(): void
    {
        $admin = $this->makeUser('admin');
        $device = $this->browserLogin($admin);
        $project = $this->enterRegistryMode();

        $created = $this->send($device, 'POST', self::URL, ['name' => 'Web app', 'kind' => 'publishable'])->assertCreated();
        $key = (string) $created->json('data.key');
        $this->assertMatchesRegularExpression('/^sl_pk_[A-Za-z0-9]{40}$/', $key);
        $created->assertJsonPath('data.kind', 'publishable')->assertJsonPath('data.status', 'active');

        $secret = (string) $this->send($device, 'POST', self::URL, ['name' => 'Server', 'kind' => 'secret', 'expires_at' => now()->addMonth()->toIso8601String()])
            ->assertCreated()->json('data.key');
        $this->assertStringStartsWith('sl_sk_', $secret);

        $list = $this->send($device, 'GET', self::URL)->assertOk();
        $list->assertJsonPath('data.meta.available', true)->assertJsonPath('data.meta.project.ref', $project->ref);
        $this->assertCount(2, $list->json('data.keys'));
        $this->assertSame(substr($secret, 0, 14), $list->json('data.keys.0.prefix'));
        foreach ([$key, $secret] as $clear) {
            $this->assertStringNotContainsString($clear, (string) $list->getContent());
            $this->assertStringNotContainsString($clear, (string) json_encode(Activity::query()->get()->toArray()));
        }
        $this->assertDatabaseMissing('project_api_keys', ['hash' => $key], 'platform');

        $id = (int) $created->json('data.id');
        $this->send($device, 'DELETE', self::URL.'/'.$id)->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->assertNull(app(ProjectApiKeys::class)->verify($key, app(ProjectRegistry::class)->toProject($project)));
        $this->assertNotNull(Activity::query()->where('event', 'project_api_key.revoked')->first());
        $this->assertSame($admin->id, Activity::query()->where('event', 'project_api_key.created')->firstOrFail()->causer_id);
    }

    public function test_the_input_is_validated_and_a_key_of_another_project_is_out_of_reach(): void
    {
        $device = $this->browserLogin($this->makeUser('admin'));
        $project = $this->enterRegistryMode();

        $this->send($device, 'POST', self::URL, ['name' => '', 'kind' => 'publishable'])->assertStatus(422);
        $this->send($device, 'POST', self::URL, ['name' => 'x', 'kind' => 'root'])->assertStatus(422);
        $this->send($device, 'POST', self::URL, ['name' => 'x', 'kind' => 'secret', 'expires_at' => now()->subDay()->toIso8601String()])->assertStatus(422);

        $other = PlatformProject::query()->create(array_merge($project->only(['db_host', 'db_port', 'db_name', 'db_username', 'db_password']), ['ref' => str_repeat('z', 20), 'name' => 'Other', 'status' => 'active']));
        [$foreign] = app(ProjectApiKeys::class)->create($other->id, ProjectApiKey::SECRET, 'foreign');
        $this->send($device, 'DELETE', self::URL.'/'.$foreign->id)->assertStatus(404);
        $this->assertNull($foreign->refresh()->revoked_at);
    }

    public function test_only_an_administrator_with_a_fresh_session_manages_the_keys_and_never_a_token(): void
    {
        $guest = ['jar' => []];
        $this->send($guest, 'GET', self::URL)->assertStatus(401);

        $member = $this->browserLogin($this->makeUser());
        $this->send($member, 'GET', self::URL)->assertStatus(403);

        $admin = $this->makeUser('admin');
        $token = ['token' => app(AccessTokens::class)->create($admin, 'all', AccessTokenScopes::ALL, now()->addDay())['plain']];
        $this->send($token, 'GET', self::URL)->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');

        $device = $this->browserLogin($admin);
        $this->enterRegistryMode();
        $this->travel(10)->minutes();
        $this->send($device, 'POST', self::URL, ['name' => 'x', 'kind' => 'secret'])
            ->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->assertSame(0, ProjectApiKey::query()->count());
    }

    /**
     * Registry mode with one project that answers on the host of the tests
     * and shares its database (the registry lives in the test transaction).
     */
    private function enterRegistryMode(): PlatformProject
    {
        $pdo = DB::connection()->getPdo();
        $platform = DB::connection('platform');
        $platform->setPdo($pdo)->setReadPdo($pdo);
        $level = DB::connection()->transactionLevel();
        (function (int $level): void {
            $this->transactions = $level;
        })->call($platform, $level);

        $this->assertSame(0, Artisan::call('platform:install'));
        config(['projects.mode' => 'registry']);

        $project = PlatformProject::query()->orderBy('id')->firstOrFail();

        return $project;
    }
}
