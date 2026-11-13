<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Models\Chat\Channel;
use App\Services\Chat\PhoenixRealtime;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use SupabaseLaravel\Realtime\Events\PostgresChange;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;

/**
 * Chat over the Supabase Realtime (Phoenix) server: a token for the
 * signed-in account, and each change of a message sent once to the room of
 * its channel instead of member by member.
 */
class ChatPhoenixTest extends ChatTestCase
{
    private const SECRET = 'a-shared-secret-of-at-least-32-characters';

    public function test_the_chat_says_it_only_uses_pusher_when_the_server_is_off(): void
    {
        $this->actingAsUser($this->makeUser())->getJson('/api/chat/realtime')
            ->assertOk()->assertExactJson(['data' => ['enabled' => false]]);
    }

    public function test_a_signed_in_account_gets_a_short_lived_token_bound_to_its_id(): void
    {
        $this->switchOn();
        $user = $this->makeUser();

        $data = $this->actingAsUser($user)->getJson('/api/chat/realtime')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.url', 'ws://realtime-dev.test:4000/socket')
            ->assertJsonPath('data.topic_prefix', 'chat:')
            ->json('data');

        [$header, $payload, $signature] = explode('.', (string) $data['token']);
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "{$header}.{$payload}", self::SECRET, true)), '+/', '-_'), '=');

        $this->assertSame($expected, $signature);
        $this->assertSame('authenticated', $claims['role']);
        $this->assertSame((string) $user->id, $claims['sub']);
        $this->assertEqualsWithDelta(now()->getTimestamp() + 600, $claims['exp'], 5);

    }

    public function test_a_change_goes_once_to_the_room_of_its_channel_and_no_longer_member_by_member(): void
    {
        $this->switchOn();
        Http::fake(['*' => Http::response(['ok' => true], 202)]);

        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob);
        foreach ([$alice, $bob] as $user) {
            app(SubscriptionStore::class)->record($user->id, 'chat_messages', "1000.{$user->id}");
        }
        Realtime::drain();
        Http::fake(['*' => Http::response(['ok' => true], 202)]);
        Event::fake([PostgresChange::class]);

        $message = $this->say($channel, $alice, 'hello room');
        Realtime::drain();

        Http::assertSent(function (Request $request) use ($channel, $message): bool {
            $sent = $request->data()['messages'][0] ?? [];

            return $request->url() === 'http://phoenix.test:4000/api/broadcast'
                && $request->hasHeader('Host', 'realtime-dev.test')
                && str_starts_with((string) $request->header('Authorization')[0], 'Bearer ')
                && $sent['topic'] === "chat:{$channel->id}"
                && $sent['private'] === true
                && $sent['event'] === PhoenixRealtime::EVENT
                && $sent['payload']['type'] === 'INSERT'
                && $sent['payload']['record']['id'] === $message->id
                && $sent['payload']['record']['body'] === 'hello room';
        });

        $toMembers = Event::dispatched(PostgresChange::class, fn (PostgresChange $event): bool => $event->table() === 'chat_messages');
        $this->assertCount(0, $toMembers, 'the messages are not also sent member by member');
    }

    private function switchOn(): void
    {
        config([
            'chat.phoenix.enabled' => true,
            'chat.phoenix.url' => 'http://phoenix.test:4000',
            'chat.phoenix.host' => 'realtime-dev.test',
            'chat.phoenix.ws_url' => 'ws://realtime-dev.test:4000/socket',
            'chat.phoenix.jwt_secret' => self::SECRET,
        ]);
    }
}
