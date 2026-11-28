<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectApiKey;
use App\Models\User;
use App\Platform\ProjectApiKeys;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Auth\Models\AuditLog;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\OneTimeToken;

/**
 * A project's secret key is the administration credential of GoTrue
 * (supabase-js `auth.admin` with the service_role key): without a user, it
 * lists, creates, updates and deletes the accounts and generates their
 * links, with no administrator role, second factor nor recent
 * authentication, and the audit log records `service_role`. A user next to
 * the key is still that user, a publishable key or no key is nobody, and
 * the SSO providers and the auth settings keep needing an administrator.
 */
class ProjectServiceRoleAdminTest extends ProjectsTestCase
{
    private const HOST = 'a.projects.test';

    private PlatformProject $project;

    private string $secret;

    private string $publishable;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Role::findOrCreate('user', 'api');
        Role::findOrCreate('admin', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->installPlatform();
        config(['projects.mode' => 'registry']);
        $this->project = $this->registerProject('a', self::HOST);

        [, $this->publishable] = app(ProjectApiKeys::class)->create($this->project->id, ProjectApiKey::PUBLISHABLE, 'web');
        [, $this->secret] = app(ProjectApiKeys::class)->create($this->project->id, ProjectApiKey::SECRET, 'server');
    }

    public function test_the_secret_key_administers_the_accounts_as_the_service(): void
    {
        $key = ['apikey' => $this->secret, 'Authorization' => 'Bearer '.$this->secret];

        $id = $this->send('POST', '/auth/v1/admin/users', $key, ['email' => 'Made@Example.com', 'email_confirm' => true, 'user_metadata' => ['plan' => 'free']])
            ->assertOk()
            ->assertJsonPath('email', 'made@example.com')
            ->json('id');

        $this->assertContains($id, array_column($this->send('GET', '/auth/v1/admin/users', $key)->assertOk()->json('users'), 'id'));
        $this->send('GET', "/auth/v1/admin/users/{$id}", $key)->assertOk()->assertJsonPath('user_metadata.plan', 'free');

        $this->send('PUT', "/auth/v1/admin/users/{$id}", $key, ['user_metadata' => ['plan' => 'pro'], 'ban_duration' => '1h'])
            ->assertOk()
            ->assertJsonPath('user_metadata.plan', 'pro');
        $this->assertNotNull(User::query()->findOrFail($id)->banned_until);

        $link = $this->send('POST', '/auth/v1/admin/generate_link', $key, ['type' => 'recovery', 'email' => 'made@example.com'])
            ->assertOk()
            ->assertJsonPath('verification_type', 'recovery');
        $this->assertNotEmpty($link->json('hashed_token'));
        $this->assertSame(1, OneTimeToken::query()->where('user_id', $id)->count());

        $this->send('GET', "/auth/v1/admin/users/{$id}/factors", $key)->assertOk()->assertExactJson([]);
        $this->send('GET', "/auth/v1/admin/users/{$id}/sessions", $key)->assertOk();

        $this->send('DELETE', "/auth/v1/admin/users/{$id}", $key, ['should_soft_delete' => true])->assertOk();
        $this->send('GET', "/auth/v1/admin/users/{$id}", $key)->assertStatus(404);
        $this->assertNotNull(User::query()->findOrFail($id)->getAttribute('deleted_at'));

        $other = $this->send('POST', '/auth/v1/admin/users', ['apikey' => $this->secret], ['email' => 'gone@example.com'])->assertOk()->json('id');
        $this->send('DELETE', "/auth/v1/admin/users/{$other}", ['apikey' => $this->secret])->assertOk();
        $this->assertNull(User::query()->find($other));

        foreach (['admin_user_created', 'admin_user_updated', 'admin_link_generated', 'admin_user_deleted', 'user_banned'] as $event) {
            $entries = AuditLog::query()->where('event', $event)->get();

            $this->assertNotEmpty($entries, $event);
            foreach ($entries as $entry) {
                $this->assertSame('service_role', $entry->payload['by'], $event);
            }
        }
    }

    /**
     * An administrator opens the Studio (SQL writes, roles, keys), which is
     * more than service_role may do: the service key never takes one over,
     * never acts on one and never makes one.
     */
    public function test_the_service_never_reaches_an_administrator(): void
    {
        $admin = $this->makeUser('admin');
        $key = ['apikey' => $this->secret];

        $this->send('PUT', "/auth/v1/admin/users/{$admin->id}", $key, ['email' => 'moved-admin@example.com'])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'admin_target');
        $this->send('PUT', "/auth/v1/admin/users/{$admin->id}", $key, ['password' => 'a-new-password-123'])->assertForbidden();
        $this->send('PUT', "/auth/v1/admin/users/{$admin->id}", $key, ['ban_duration' => '1h'])->assertForbidden();
        $this->send('DELETE', "/auth/v1/admin/users/{$admin->id}", $key)->assertForbidden();
        $this->assertSame($admin->email, User::query()->findOrFail($admin->id)->email);
        $this->assertNull(User::query()->findOrFail($admin->id)->banned_until);

        $this->send('POST', '/auth/v1/admin/generate_link', $key, ['type' => 'magiclink', 'email' => $admin->email])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'admin_target');

        // An administrator invited and not yet in: the invite link would open it.
        $pending = $this->makeUser('admin');
        $pending->forceFill(['email_verified_at' => null, 'invited_at' => now()])->save();
        $this->send('POST', '/auth/v1/admin/generate_link', $key, ['type' => 'invite', 'email' => $pending->email])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'admin_target');

        $this->send('POST', '/auth/v1/admin/users', $key, ['email' => 'new-admin@example.com', 'role' => 'admin'])->assertForbidden();
        $this->assertNull(User::query()->where('email', 'new-admin@example.com')->first());

        $user = $this->send('POST', '/auth/v1/admin/users', $key, ['email' => 'member@example.com'])->assertOk()->json('id');
        $this->send('PUT', "/auth/v1/admin/users/{$user}", $key, ['role' => 'admin'])->assertForbidden();
        $this->assertFalse(User::query()->findOrFail($user)->hasRole('admin'));

        $this->send('POST', '/auth/v1/admin/invite', $key, ['email' => 'guest@example.com'])->assertCreated();
        $this->assertNull(User::query()->where('email', 'guest@example.com')->sole()->invited_by);
    }

    public function test_without_the_secret_key_the_administration_stays_closed(): void
    {
        $target = $this->makeUser();
        $endpoints = [
            ['GET', '/auth/v1/admin/users', []],
            ['POST', '/auth/v1/admin/users', ['email' => 'created@example.com']],
            ['PUT', "/auth/v1/admin/users/{$target->id}", ['user_metadata' => ['plan' => 'pro']]],
            ['DELETE', "/auth/v1/admin/users/{$target->id}", []],
            ['POST', '/auth/v1/admin/generate_link', ['type' => 'magiclink', 'email' => $target->email]],
        ];

        foreach ($endpoints as [$method, $uri, $body]) {
            $this->send($method, $uri, [], $body)->assertUnauthorized();
            $this->send($method, $uri, ['apikey' => $this->publishable], $body)->assertUnauthorized();
            // Supabase refuses its secret keys in a browser.
            $this->send($method, $uri, ['apikey' => $this->secret, 'Origin' => 'https://app.example.com'], $body)
                ->assertUnauthorized()
                ->assertJsonPath('code', 'secret_key_in_browser');
        }

        $this->assertDatabaseMissing('users', ['email' => 'created@example.com']);
        $this->assertNotNull($target->fresh());
        $this->assertDatabaseMissing('auth_one_time_tokens', ['user_id' => $target->id]);

        // The rest of /auth/v1 still wants a person.
        foreach ([['GET', '/auth/v1/user'], ['GET', '/auth/v1/admin/settings'], ['GET', '/auth/v1/admin/sso/providers']] as [$method, $uri]) {
            $status = $this->send($method, $uri, ['apikey' => $this->secret])->getStatusCode();

            $this->assertContains($status, [401, 403], "{$method} {$uri} answered {$status}");
        }
    }

    public function test_a_user_next_to_the_key_is_still_that_user(): void
    {
        $target = $this->makeUser();

        // Not an administrator: refused, the key changes nothing.
        Sanctum::actingAs($this->makeUser(), ['*'], 'sanctum');
        $this->atHost(self::HOST)->getJson('/auth/v1/admin/users', ['apikey' => $this->secret])->assertForbidden();

        // An administrator reads; a write still needs a recent authentication.
        Sanctum::actingAs($this->makeUser('admin'), ['*'], 'sanctum');
        $this->atHost(self::HOST)->getJson('/auth/v1/admin/users', ['apikey' => $this->secret])->assertOk();
        $this->atHost(self::HOST)->deleteJson("/auth/v1/admin/users/{$target->id}", [], ['apikey' => $this->secret])
            ->assertForbidden()
            ->assertJsonPath('reauthentication_required', true);

        $this->assertNotNull($target->fresh());
        $this->assertSame(0, AuthSession::query()->where('user_id', $target->id)->count());
    }

    private function makeUser(string $role = 'user'): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $data
     */
    private function send(string $method, string $uri, array $headers = [], array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->atHost(self::HOST)->json($method, $uri, $data, $headers);
    }
}
