<?php

declare(strict_types=1);

namespace Tests\Feature\Realtime;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use SupabaseLaravel\Realtime\Contracts\RoomAuthorizer;
use SupabaseLaravel\Realtime\Events\RoomMessage;

/**
 * Who may join the realtime channels through the application's single
 * /api/broadcasting/auth endpoint, and the server-side relay of room
 * messages. The Pusher broadcaster is selected before the providers boot
 * so the channel rules are registered on it (signing only, no network).
 */
class ChannelAuthorizationTest extends RealtimeTestCase
{
    private const AUTH_ENDPOINT = '/api/broadcasting/auth';

    private const SOCKET_ID = '1234.5678';

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';

        $app->booting(function () use ($app): void {
            $app['config']->set([
                'broadcasting.default' => 'pusher',
                'broadcasting.connections.pusher.key' => 'test-key',
                'broadcasting.connections.pusher.secret' => 'test-secret',
                'broadcasting.connections.pusher.app_id' => 'test-app',
            ]);
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createNotesTable();
        $this->publishNotes();
        // Rooms are closed by default: the tests below open the lobby.
        config(['realtime.rooms.open' => ['lobby', 'support-*']]);
    }

    public function test_a_room_not_declared_open_is_refused_at_join_and_at_relay(): void
    {
        Event::fake([RoomMessage::class]);
        Sanctum::actingAs($this->makeUser());

        $this->authorizeChannel('presence-realtime.room.secret')->assertForbidden();
        $this->postJson('/realtime/v1/broadcast', ['room' => 'secret', 'event' => 'typing'])->assertForbidden();
        Event::assertNotDispatched(RoomMessage::class);

        $this->authorizeChannel('presence-realtime.room.support-42')->assertOk();
        $this->postJson('/realtime/v1/broadcast', ['room' => 'support-42', 'event' => 'typing'])->assertStatus(202);

        config(['realtime.rooms.open' => []]);
        $this->authorizeChannel('presence-realtime.room.lobby')->assertForbidden();
        $this->postJson('/realtime/v1/broadcast', ['room' => 'lobby', 'event' => 'typing'])->assertForbidden();
    }

    public function test_a_user_who_may_read_the_table_joins_its_channel_and_is_recorded_as_subscriber(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $this->authorizeChannel('private-realtime.'.self::NOTES)
            ->assertOk()
            ->assertJsonStructure(['auth']);

        $this->assertDatabaseHas('realtime_subscriptions', [
            'user_id' => $user->id,
            'table_name' => self::NOTES,
            'socket_id' => self::SOCKET_ID,
        ]);
    }

    public function test_an_unpublished_table_channel_is_refused(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->authorizeChannel('private-realtime.categories')->assertForbidden();
        $this->assertDatabaseCount('realtime_subscriptions', 0);
    }

    public function test_a_table_the_role_cannot_select_is_refused(): void
    {
        Schema::create('realtime_private', function (Blueprint $table): void {
            $table->id();
            $table->enableRowLevelSecurity();
        });
        $this->setPublications(['realtime_private' => 'realtime_private']);
        Sanctum::actingAs($this->makeUser());

        $this->authorizeChannel('private-realtime.realtime_private')->assertForbidden();
    }

    public function test_a_gate_check_declared_on_the_publication_decides_instead_of_the_privilege(): void
    {
        $allowed = $this->makeUser();
        $refused = $this->makeUser();
        Gate::define('realtime-notes-test', fn (User $user): bool => $user->id === $allowed->id);
        $this->setPublications([self::NOTES => ['visibility' => 'table', 'can' => ['realtime-notes-test']]]);

        Sanctum::actingAs($allowed);
        $this->authorizeChannel('private-realtime.'.self::NOTES)->assertOk();
        // Table visibility: no per-user subscription to record.
        $this->assertDatabaseCount('realtime_subscriptions', 0);

        Sanctum::actingAs($refused);
        $this->authorizeChannel('private-realtime.'.self::NOTES)->assertForbidden();
    }

    public function test_an_unverified_or_blocked_account_is_refused_every_channel(): void
    {
        Sanctum::actingAs($this->makeUser(verified: false));

        $this->authorizeChannel('private-realtime.'.self::NOTES)->assertForbidden();
        $this->authorizeChannel('presence-realtime.room.lobby')->assertForbidden();
    }

    public function test_a_user_joins_their_own_channel_only(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        Sanctum::actingAs($user);

        $this->authorizeChannel("private-realtime.user.{$user->id}")->assertOk();
        $this->authorizeChannel("private-realtime.user.{$other->id}")->assertForbidden();
    }

    public function test_a_room_announces_the_member_to_the_others(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $response = $this->authorizeChannel('presence-realtime.room.lobby')->assertOk();

        $data = json_decode((string) $response->json('channel_data'), true);
        $this->assertSame((string) $user->id, (string) $data['user_id']);
        $this->assertSame($user->first_name, $data['user_info']['first_name']);
        $this->assertSame($user->last_name, $data['user_info']['last_name']);
        $this->assertArrayNotHasKey('email', $data['user_info']);
    }

    public function test_a_guest_is_refused(): void
    {
        $this->authorizeChannel('private-realtime.'.self::NOTES)->assertUnauthorized();
        $this->authorizeChannel('presence-realtime.room.lobby')->assertUnauthorized();
        $this->postJson('/realtime/v1/broadcast', ['room' => 'lobby', 'event' => 'typing'])->assertUnauthorized();
    }

    public function test_the_broadcast_endpoint_relays_a_message_to_the_other_members_of_the_room(): void
    {
        Event::fake([RoomMessage::class]);
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $this->postJson('/realtime/v1/broadcast', [
            'room' => 'lobby',
            'event' => 'typing',
            'payload' => ['at' => 'now'],
            'socket_id' => self::SOCKET_ID,
        ])->assertStatus(202)->assertJson(['data' => ['channel' => 'presence-realtime.room.lobby', 'event' => 'typing'], 'error' => null]);

        Event::assertDispatched(RoomMessage::class, function (RoomMessage $message) use ($user): bool {
            $this->assertSame('presence-realtime.room.lobby', (string) $message->broadcastOn());
            $this->assertSame('typing', $message->broadcastAs());
            $this->assertSame(['payload' => ['at' => 'now'], 'from' => $user->id], $message->broadcastWith());
            $this->assertSame(self::SOCKET_ID, $message->socket, 'the sender is excluded, like toOthers()');

            return true;
        });
    }

    public function test_the_broadcast_endpoint_validates_its_input(): void
    {
        Event::fake([RoomMessage::class]);
        Sanctum::actingAs($this->makeUser());

        $this->postJson('/realtime/v1/broadcast', ['room' => 'lobby', 'event' => 'pusher:subscribe'])
            ->assertUnprocessable()->assertJsonValidationErrors(['event']);
        $this->postJson('/realtime/v1/broadcast', ['room' => 'bad room', 'event' => 'typing'])
            ->assertUnprocessable()->assertJsonValidationErrors(['room']);
        $this->postJson('/realtime/v1/broadcast', ['room' => 'lobby', 'event' => 'typing', 'payload' => ['blob' => str_repeat('x', 11 * 1024)]])
            ->assertUnprocessable()->assertJsonValidationErrors(['payload']);

        Event::assertNotDispatched(RoomMessage::class);
    }

    public function test_the_broadcast_endpoint_refuses_a_room_the_user_may_not_join(): void
    {
        Event::fake([RoomMessage::class]);
        $this->app->instance(RoomAuthorizer::class, new class implements RoomAuthorizer
        {
            public function join(Authenticatable $user, string $room): array|false
            {
                return $room === 'open' ? ['id' => $user->getAuthIdentifier()] : false;
            }
        });
        Sanctum::actingAs($this->makeUser());

        $this->postJson('/realtime/v1/broadcast', ['room' => 'closed', 'event' => 'typing'])->assertForbidden();
        $this->authorizeChannel('presence-realtime.room.closed')->assertForbidden();
        $this->postJson('/realtime/v1/broadcast', ['room' => 'open', 'event' => 'typing'])->assertStatus(202);
        $this->authorizeChannel('presence-realtime.room.open')->assertOk();

        Event::assertDispatchedTimes(RoomMessage::class, 1);
    }

    public function test_the_only_authorization_endpoint_is_the_gated_one(): void
    {
        Sanctum::actingAs($this->makeUser());
        $this->postJson('/broadcasting/auth', [
            'socket_id' => self::SOCKET_ID,
            'channel_name' => 'private-realtime.'.self::NOTES,
        ])->assertNotFound();
    }

    private function authorizeChannel(string $channel): TestResponse
    {
        return $this->postJson(self::AUTH_ENDPOINT, [
            'socket_id' => self::SOCKET_ID,
            'channel_name' => $channel,
        ]);
    }
}
