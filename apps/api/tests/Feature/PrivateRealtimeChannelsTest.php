<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\BackupCompletedNotification;
use App\Models\Menu;
use App\Models\User;
use App\Notifications\MenuUpdatedNotification;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The `menus` and `global-backup-status` channels used to be public: anybody
 * holding the public Pusher key could receive the whole menu tree and follow
 * the backups. They are private now, authorized in routes/channels.php
 * through the single /api/broadcasting/auth endpoint (auth:sanctum,
 * user.is.blocked, otp.verified).
 */
class PrivateRealtimeChannelsTest extends TestCase
{
    use RefreshDatabase;

    private const AUTH_ENDPOINT = '/api/broadcasting/auth';

    private const SOCKET_ID = '1234.5678';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // phpunit.xml selects the `null` broadcaster, whose auth() accepts
        // everything: authorize with the real Pusher one (signing only, no
        // network call) and register the channels on it.
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => 'test-app',
        ]);
        app(BroadcastManager::class)->forgetDrivers();
        require base_path('routes/channels.php');
    }

    // ---------------------------------------------------------------------
    // Authorization
    // ---------------------------------------------------------------------

    public function test_a_verified_user_may_join_the_menus_channel(): void
    {
        Sanctum::actingAs($this->makeUser('user'));

        $this->authorizeChannel('private-menus')
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_an_admin_may_join_the_menus_channel(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->authorizeChannel('private-menus')->assertOk();
    }

    public function test_an_unverified_account_is_refused_the_menus_channel(): void
    {
        Sanctum::actingAs($this->makeUser('user', verified: false));

        $this->authorizeChannel('private-menus')->assertForbidden();
    }

    public function test_a_regular_user_is_refused_the_backup_channel(): void
    {
        Sanctum::actingAs($this->makeUser('user'));

        $this->authorizeChannel('private-global-backup-status')->assertForbidden();
    }

    public function test_an_admin_may_join_the_backup_channel(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->authorizeChannel('private-global-backup-status')
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_a_guest_is_refused_both_channels(): void
    {
        $this->authorizeChannel('private-menus')->assertUnauthorized();
        $this->authorizeChannel('private-global-backup-status')->assertUnauthorized();
    }

    public function test_a_blocked_admin_is_refused_the_backup_channel(): void
    {
        $admin = $this->makeUser('admin');
        $admin->forceFill(['is_blocked' => true])->save();
        Sanctum::actingAs($admin);

        $this->authorizeChannel('private-global-backup-status')->assertForbidden();
    }

    /**
     * BroadcastServiceProvider used to declare a second endpoint behind
     * auth:sanctum alone, which skipped the blocked-account and second-factor
     * gates.
     */
    public function test_the_only_authorization_endpoint_is_the_gated_one(): void
    {
        $endpoints = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_ends_with($route->uri(), 'broadcasting/auth'));

        $this->assertSame(['api/broadcasting/auth'], $endpoints->map->uri()->values()->all());
        $this->assertEqualsCanonicalizing(
            ['api', 'auth:sanctum', 'user.is.blocked', 'otp.verified'],
            $endpoints->first()->gatherMiddleware(),
        );

        Sanctum::actingAs($this->makeUser('admin'));
        $this->postJson('/broadcasting/auth', [
            'socket_id' => self::SOCKET_ID,
            'channel_name' => 'private-global-backup-status',
        ])->assertNotFound();
    }

    // ---------------------------------------------------------------------
    // Broadcasting
    // ---------------------------------------------------------------------

    public function test_menu_updates_are_broadcast_on_the_private_channel(): void
    {
        $spy = $this->spyBroadcaster();
        $user = $this->makeUser('user');

        Notification::send($user, new MenuUpdatedNotification(Menu::query()->get(), 'updated', 0));

        $this->assertCount(1, $spy->sent);
        $this->assertSame('menus.updated', $spy->sent[0]['event']);
        $this->assertOnlyPrivateChannel('private-menus', $spy->sent[0]['channels']);
        $this->assertSame('updated', $spy->sent[0]['payload']['action']);
    }

    public function test_backup_outcomes_are_broadcast_on_the_private_channel(): void
    {
        $spy = $this->spyBroadcaster();

        broadcast(new BackupCompletedNotification('completed', 'done', 'job-1'));

        $this->assertCount(1, $spy->sent);
        $this->assertSame(BackupCompletedNotification::class, $spy->sent[0]['event']);
        $this->assertOnlyPrivateChannel('private-global-backup-status', $spy->sent[0]['channels']);
        $this->assertSame('completed', $spy->sent[0]['payload']['status']);
        $this->assertSame('job-1', $spy->sent[0]['payload']['backup_identifier']);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function makeUser(string $role, bool $verified = true): User
    {
        $user = User::factory()->create([
            'email_verified_at' => $verified ? now() : null,
            'otp_enabled' => false,
        ]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function authorizeChannel(string $channel): TestResponse
    {
        return $this->postJson(self::AUTH_ENDPOINT, [
            'socket_id' => self::SOCKET_ID,
            'channel_name' => $channel,
        ]);
    }

    /**
     * @param  array<int, mixed>  $channels
     */
    private function assertOnlyPrivateChannel(string $expected, array $channels): void
    {
        $this->assertCount(1, $channels);
        $this->assertInstanceOf(PrivateChannel::class, $channels[0]);
        $this->assertSame($expected, $channels[0]->name);
    }

    /**
     * Replaces the broadcaster with one that records what would be sent.
     */
    private function spyBroadcaster(): object
    {
        $spy = new class extends Broadcaster
        {
            /** @var list<array{channels: array<int, mixed>, event: string, payload: array<string, mixed>}> */
            public array $sent = [];

            public function auth($request): mixed
            {
                return null;
            }

            public function validAuthenticationResponse($request, $result): mixed
            {
                return null;
            }

            public function broadcast(array $channels, $event, array $payload = []): void
            {
                $this->sent[] = ['channels' => $channels, 'event' => $event, 'payload' => $payload];
            }
        };

        $manager = app(BroadcastManager::class);
        $manager->extend('spy', fn () => $spy);
        config([
            'broadcasting.connections.spy' => ['driver' => 'spy'],
            'broadcasting.default' => 'spy',
        ]);
        $manager->forgetDrivers();

        return $spy;
    }
}
