<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Models\Chat\Channel;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use SupabaseLaravel\Realtime\Events\PostgresChange;
use SupabaseLaravel\Realtime\Events\RoomMessage;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;

/**
 * Realtime of the chat, on packages/realtime only: messages and memberships
 * are database changes captured in the outbox and broadcast to the
 * subscribers the row policies allow; "is typing" and presence go through
 * the rooms `chat-{channel}` / `chat-lobby`, admitted by ChatRoomAuthorizer.
 *
 * The Pusher broadcaster is selected before the providers boot so that the
 * channel rules are registered on it (signing only, no network).
 */
class ChatRealtimeTest extends ChatTestCase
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
                'broadcasting.connections.pusher.client_options.handler' => self::offlinePusher(),
            ]);
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The listener is a console process whose default guard has a user
        // provider. Sanctum::actingAs() makes `sanctum` (no provider) the
        // default guard of the test process: name the provider instead.
        config(['realtime.user_provider' => 'users']);
    }

    public function test_the_chat_tables_are_published_with_row_visibility(): void
    {
        $published = Realtime::published();

        $this->assertSame(['insert', 'update'], $published['chat_messages'] ?? null);
        $this->assertSame(['insert', 'update', 'delete'], $published['chat_members'] ?? null);
        $this->assertArrayNotHasKey('chat_reads', $published);
        $this->assertArrayNotHasKey('chat_channels', $published);
        $this->assertSame('row', config('realtime.publications.chat_messages.visibility'));
        $this->assertSame('row', config('realtime.publications.chat_members.visibility'));
    }

    public function test_a_new_message_reaches_the_members_of_its_channel_and_nobody_else(): void
    {
        [$alice, $bob, $outsider, $channel] = $this->scene();
        Event::fake([PostgresChange::class]);

        $id = $this->actingAsUser($alice)
            ->postJson("/api/chat/channels/{$channel->id}/messages", ['body' => 'hello <b>bob</b>'])
            ->assertCreated()
            ->json('data.id');

        Realtime::drain();

        $events = $this->changes('chat_messages');
        $this->assertCount(1, $events);
        $this->assertSame('INSERT', $events[0]->type());
        $this->assertEqualsCanonicalizing([$this->userChannel($alice), $this->userChannel($bob)], $events[0]->channelNames());
        $this->assertNotContains($this->userChannel($outsider), $events[0]->channelNames());
        $this->assertSame($id, $events[0]->payload['record']['id']);
        $this->assertSame('hello <b>bob</b>', $events[0]->payload['record']['body']);
        $this->assertSame($channel->id, $events[0]->payload['record']['channel_id']);
        $this->assertSame($alice->id, $events[0]->payload['record']['user_id']);
    }

    public function test_an_edit_a_deletion_and_a_reply_are_broadcast_as_updates(): void
    {
        [$alice, $bob, , $channel] = $this->scene();
        $message = $this->say($channel, $alice, 'first');
        Realtime::drain();
        Event::fake([PostgresChange::class]);

        $this->actingAsUser($alice)->patchJson("/api/chat/messages/{$message->id}", ['body' => 'second'])->assertOk();
        $this->actingAsUser($bob)->postJson("/api/chat/channels/{$channel->id}/messages", ['body' => 'reply', 'parent_id' => $message->id])->assertCreated();
        $this->actingAsUser($alice)->deleteJson("/api/chat/messages/{$message->id}")->assertOk();
        Realtime::drain();

        $updates = array_values(array_filter(
            $this->changes('chat_messages'),
            fn (PostgresChange $event): bool => $event->type() === 'UPDATE' && $event->payload['record']['id'] === $message->id,
        ));

        // The edit, the reply counter (written by the trigger), the deletion.
        $this->assertCount(3, $updates);
        foreach ($updates as $update) {
            $this->assertEqualsCanonicalizing([$this->userChannel($alice), $this->userChannel($bob)], $update->channelNames());
            // Row visibility: the old row is its key only.
            $this->assertSame(['id' => $message->id], $update->payload['old_record']);
        }
        // Visibility is evaluated on the current row: once deleted, every
        // pending change of that message carries the emptied row.
        $this->assertNull($updates[2]->payload['record']['body']);
        $this->assertNotNull($updates[2]->payload['record']['deleted_at']);
    }

    public function test_an_invitation_reaches_the_newcomer_and_a_removed_member_stops_receiving(): void
    {
        [$alice, $bob, $outsider, $channel] = $this->scene();
        Event::fake([PostgresChange::class]);

        $this->actingAsUser($alice)->postJson("/api/chat/channels/{$channel->id}/members", ['user_ids' => [$outsider->id]])->assertCreated();
        Realtime::drain();

        $joined = $this->changes('chat_members');
        $this->assertCount(1, $joined);
        $this->assertSame($outsider->id, $joined[0]->payload['record']['user_id']);
        $this->assertContains($this->userChannel($outsider), $joined[0]->channelNames());

        $this->actingAsUser($alice)->deleteJson("/api/chat/channels/{$channel->id}/members/{$bob->id}")->assertNoContent();
        $this->actingAsUser($alice)->postJson("/api/chat/channels/{$channel->id}/messages", ['body' => 'after bob left'])->assertCreated();
        Realtime::drain();

        $message = $this->changes('chat_messages')[0];
        $this->assertEqualsCanonicalizing([$this->userChannel($alice), $this->userChannel($outsider)], $message->channelNames());
    }

    public function test_a_blocked_member_no_longer_receives_messages(): void
    {
        [$alice, $bob, , $channel] = $this->scene();
        Event::fake([PostgresChange::class]);

        $bob->forceFill(['is_blocked' => true])->saveQuietly();
        $this->subscribe($bob);
        $this->say($channel, $alice, 'not for a blocked account');
        Realtime::drain();

        $this->assertSame([$this->userChannel($alice)], $this->changes('chat_messages')[0]->channelNames());
    }

    public function test_only_members_subscribe_to_the_room_of_a_channel_and_relay_typing(): void
    {
        [$alice, , $outsider, $channel] = $this->scene();
        $room = "chat-{$channel->id}";
        Event::fake([RoomMessage::class]);

        $this->actingAsUser($alice);
        $this->authorizeChannel("presence-realtime.room.{$room}")->assertOk()->assertJsonStructure(['auth', 'channel_data']);
        $this->postJson('/realtime/v1/broadcast', ['room' => $room, 'event' => 'typing', 'payload' => ['thread' => null]])->assertStatus(202);
        Event::assertDispatched(RoomMessage::class, fn (RoomMessage $event): bool => $event->event === 'typing' && $event->from === $alice->id);

        $this->actingAsUser($outsider);
        $this->authorizeChannel("presence-realtime.room.{$room}")->assertForbidden();
        $this->postJson('/realtime/v1/broadcast', ['room' => $room, 'event' => 'typing'])->assertForbidden();
        $this->authorizeChannel('presence-realtime.room.chat-not-a-channel')->assertForbidden();
        Event::assertDispatchedTimes(RoomMessage::class, 1);
    }

    public function test_the_lobby_is_open_to_active_accounts_and_other_rooms_stay_closed(): void
    {
        $this->actingAsUser($this->makeUser());
        $presence = $this->authorizeChannel('presence-realtime.room.chat-lobby')->assertOk()->json('channel_data');
        $this->assertSame(['id', 'first_name', 'last_name'], array_keys(json_decode((string) $presence, true)['user_info']));
        $this->authorizeChannel('presence-realtime.room.anything')->assertForbidden();

        $this->actingAsUser($this->makeUser(['email_verified_at' => null]));
        $this->authorizeChannel('presence-realtime.room.chat-lobby')->assertForbidden();
    }

    public function test_members_subscribe_to_the_message_changes_and_only_to_their_own_user_channel(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();

        $this->actingAsUser($alice);
        $this->authorizeChannel('private-realtime.chat_messages')->assertOk();
        $this->authorizeChannel('private-realtime.chat_members')->assertOk();
        $this->authorizeChannel('private-realtime.chat_reads')->assertForbidden();
        $this->authorizeChannel("private-realtime.user.{$alice->id}")->assertOk();
        $this->authorizeChannel("private-realtime.user.{$bob->id}")->assertForbidden();

        $this->assertDatabaseHas('realtime_subscriptions', ['user_id' => $alice->id, 'table_name' => 'chat_messages']);
    }

    /**
     * A private channel of Alice with Bob, and an outsider; all three
     * subscribed to the changes of both published tables.
     *
     * @return array{0: User, 1: User, 2: User, 3: Channel}
     */
    private function scene(): array
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $outsider = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob);

        foreach ([$alice, $bob, $outsider] as $user) {
            $this->subscribe($user);
        }
        DB::table('realtime_outbox')->delete();

        return [$alice, $bob, $outsider, $channel];
    }

    public function test_a_burst_of_changes_is_checked_together_and_still_follows_the_row_policies(): void
    {
        [$alice, $bob, $outsider, $channel] = $this->scene();
        $elsewhere = $this->makeChannel($outsider, Channel::TYPE_PRIVATE);
        Realtime::drain();
        Event::fake([PostgresChange::class]);

        // Three changes drained in one batch: each subscriber is asked once
        // which of them they may read (ChangeDispatcher::prime).
        $first = $this->say($channel, $alice, 'one');
        $second = $this->say($channel, $bob, 'two');
        $third = $this->say($elsewhere, $outsider, 'not for them');

        Realtime::drain();

        $names = [];
        foreach ($this->changes('chat_messages') as $event) {
            $names[$event->payload['record']['id']] = $event->channelNames();
        }

        $this->assertCount(3, $names);
        $this->assertEqualsCanonicalizing([$this->userChannel($alice), $this->userChannel($bob)], $names[$first->id]);
        $this->assertEqualsCanonicalizing([$this->userChannel($alice), $this->userChannel($bob)], $names[$second->id]);
        $this->assertSame([$this->userChannel($outsider)], $names[$third->id]);
    }

    private function subscribe(User $user): void
    {
        foreach (['chat_messages', 'chat_members'] as $table) {
            app(SubscriptionStore::class)->record($user->id, $table, "1000.{$user->id}");
        }
    }

    /**
     * @return list<PostgresChange>
     */
    private function changes(string $table): array
    {
        return Event::dispatched(PostgresChange::class, fn (PostgresChange $event): bool => $event->table() === $table)
            ->map(fn (array $arguments): PostgresChange => $arguments[0])
            ->values()
            ->all();
    }

    private function userChannel(User $user): string
    {
        return "private-realtime.user.{$user->id}";
    }

    private function authorizeChannel(string $channel): TestResponse
    {
        return $this->postJson(self::AUTH_ENDPOINT, ['socket_id' => self::SOCKET_ID, 'channel_name' => $channel]);
    }
}
