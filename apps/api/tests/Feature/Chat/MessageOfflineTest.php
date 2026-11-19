<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Models\Chat\Channel;
use App\Models\Chat\Message;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * Chat offline: a device writes with an id of its own and sends it when the
 * network is back (idempotent, never over somebody else's row), then catches
 * up on what changed while it was away.
 */
class MessageOfflineTest extends ChatTestCase
{
    private function newId(): string
    {
        return (string) Str::uuid7();
    }

    public function test_a_client_id_is_remembered_and_a_resend_finds_the_same_message(): void
    {
        $alice = $this->makeUser();
        $channel = $this->makeChannel($alice);
        $url = "/api/chat/channels/{$channel->id}/messages";
        $id = $this->newId();

        $this->actingAsUser($alice)->postJson($url, ['client_id' => $id, 'body' => 'sent from the field'])
            ->assertCreated()
            ->assertJsonPath('data.client_id', $id);
        $serverId = Message::query()->where('channel_id', $channel->id)->value('id');
        $this->assertNotSame($id, $serverId);

        // The answer was lost: the same request again is not a second message.
        $this->postJson($url, ['client_id' => strtoupper($id), 'body' => 'sent from the field'])
            ->assertOk()
            ->assertJsonPath('data.id', $serverId)
            ->assertJsonPath('data.client_id', $id)
            ->assertJsonPath('data.body', 'sent from the field');

        $this->assertSame(1, Message::query()->where('channel_id', $channel->id)->count());
    }

    public function test_a_replay_does_not_notify_the_mentions_twice(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PUBLIC, $bob);
        $url = "/api/chat/channels/{$channel->id}/messages";
        $id = $this->newId();

        $this->actingAsUser($alice)->postJson($url, ['client_id' => $id, 'body' => 'hi', 'mentions' => [$bob->id]])->assertCreated();
        $before = $bob->notifications()->count();
        $this->postJson($url, ['client_id' => $id, 'body' => 'hi', 'mentions' => [$bob->id]])->assertOk();

        $this->assertSame($before, $bob->notifications()->count());
    }

    public function test_a_client_id_of_another_account_never_collides_nor_reveals_anything(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $shared = $this->makeChannel($alice, Channel::TYPE_PUBLIC, $bob);
        $id = $this->newId();

        $this->actingAsUser($bob)->postJson("/api/chat/channels/{$shared->id}/messages", ['client_id' => $id, 'body' => 'bob wrote this'])->assertCreated();

        // The client id is the author's own: alice writing under the same one is a new message of hers, bob's is untouched.
        $this->actingAsUser($alice)->postJson("/api/chat/channels/{$shared->id}/messages", ['client_id' => $id, 'body' => 'alice too'])
            ->assertCreated()->assertJsonPath('data.body', 'alice too');

        $this->assertSame(['alice too', 'bob wrote this'], Message::query()->where('channel_id', $shared->id)->orderBy('body')->pluck('body')->all());
        $this->assertSame(1, Message::query()->where('user_id', $bob->id)->count());
    }

    public function test_the_server_id_is_never_the_one_a_client_sends(): void
    {
        $alice = $this->makeUser();
        $channel = $this->makeChannel($alice);
        $id = $this->newId();

        $this->actingAsUser($alice)->postJson("/api/chat/channels/{$channel->id}/messages", ['client_id' => $id, 'body' => 'x'])->assertCreated();
        $this->assertNull(Message::query()->find($id));
        $this->assertNotNull(Message::query()->where('client_id', $id)->first());
    }

    public function test_a_backdated_client_id_does_not_reorder_the_history_nor_hide_an_unread_message(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob);
        $url = "/api/chat/channels/{$channel->id}/messages";
        $this->say($channel, $alice, 'first');
        $last = $this->say($channel, $alice, 'second');

        // Bob has read everything.
        $this->actingAsUser($bob)->postJson("/api/chat/channels/{$channel->id}/read", ['message_id' => $last->id])->assertOk();
        $this->getJson('/api/chat/channels')->assertJsonPath('data.0.unread_count', 0);

        // Alice sends a message that claims to be from 30 days ago (and one from next year).
        $old = (string) Str::uuid7(Carbon::now()->subDays(30));
        $this->actingAsUser($alice)->postJson($url, ['client_id' => $old, 'body' => 'stealth'])->assertCreated();
        $this->postJson($url, ['client_id' => (string) Str::uuid7(Carbon::now()->addYear()), 'body' => 'end of time'])->assertCreated();

        $bodies = collect($this->getJson($url)->json('data'))->pluck('body')->all();
        $this->assertSame(['first', 'second', 'stealth', 'end of time'], $bodies);

        // Bob sees both as unread.
        $this->actingAsUser($bob)->getJson('/api/chat/channels')->assertJsonPath('data.0.unread_count', 2);
        $this->postJson("/api/chat/channels/{$channel->id}/read")->assertOk();
        $this->getJson('/api/chat/channels')->assertJsonPath('data.0.unread_count', 0);
    }

    public function test_the_old_name_of_the_field_is_still_accepted_as_an_alias(): void
    {
        $alice = $this->makeUser();
        $channel = $this->makeChannel($alice);
        $url = "/api/chat/channels/{$channel->id}/messages";
        $id = $this->newId();

        $this->actingAsUser($alice)->postJson($url, ['id' => $id, 'body' => 'queued yesterday'])
            ->assertCreated()->assertJsonPath('data.client_id', $id);
        $first = Message::query()->where('client_id', $id)->firstOrFail();
        $this->assertNotSame($id, $first->id);

        $this->postJson($url, ['id' => $id, 'body' => 'queued yesterday'])->assertOk()->assertJsonPath('data.id', $first->id);
        $this->postJson($url, ['client_id' => $id, 'body' => 'queued yesterday'])->assertOk()->assertJsonPath('data.id', $first->id);
        $this->assertSame(1, Message::query()->where('channel_id', $channel->id)->count());
    }

    public function test_the_client_id_is_not_updatable_by_its_author(): void
    {
        $alice = $this->makeUser();
        $channel = $this->makeChannel($alice);
        $id = $this->newId();
        $this->actingAsUser($alice)->postJson("/api/chat/channels/{$channel->id}/messages", ['client_id' => $id, 'body' => 'x'])->assertCreated();
        $message = Message::query()->where('client_id', $id)->firstOrFail();

        try {
            DB::transaction(fn () => Rls::asUser($alice, fn () => DB::table('chat_messages')->where('id', $message->id)->update(['client_id' => $this->newId()])));
            $this->fail('The author changed the client id.');
        } catch (QueryException $exception) {
            $this->assertSame('42501', (string) $exception->getCode());
        }

        $this->assertSame($id, $message->fresh()->client_id);
    }

    public function test_an_own_client_id_is_not_reusable_in_another_channel(): void
    {
        $alice = $this->makeUser();
        $one = $this->makeChannel($alice);
        $two = $this->makeChannel($alice);
        $id = $this->newId();

        $this->actingAsUser($alice)->postJson("/api/chat/channels/{$one->id}/messages", ['client_id' => $id, 'body' => 'a'])->assertCreated();
        $this->postJson("/api/chat/channels/{$two->id}/messages", ['client_id' => $id, 'body' => 'b'])->assertStatus(409);

        $this->assertSame($one->id, Message::query()->where('client_id', $id)->firstOrFail()->channel_id);
        $this->assertSame(0, Message::query()->where('channel_id', $two->id)->count());
    }

    public function test_membership_is_checked_again_on_the_replay(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob);
        $url = "/api/chat/channels/{$channel->id}/messages";
        $id = $this->newId();

        $this->actingAsUser($bob)->postJson($url, ['client_id' => $id, 'body' => 'before leaving'])->assertCreated();
        $this->postJson("/api/chat/channels/{$channel->id}/leave")->assertNoContent();

        // Out of the channel, the replay is refused like any message to it: nothing is answered about the old one.
        $this->postJson($url, ['client_id' => $id, 'body' => 'before leaving'])->assertNotFound();
        $this->postJson($url, ['client_id' => $this->newId(), 'body' => 'after leaving'])->assertNotFound();

        $this->assertSame(1, Message::query()->where('channel_id', $channel->id)->count());
    }

    public function test_a_client_id_must_be_a_uuid_of_any_age(): void
    {
        $alice = $this->makeUser();
        $channel = $this->makeChannel($alice);
        $url = "/api/chat/channels/{$channel->id}/messages";

        $this->actingAsUser($alice);
        $this->postJson($url, ['client_id' => (string) Str::uuid(), 'body' => 'v4'])->assertCreated();
        $this->postJson($url, ['client_id' => (string) Str::uuid7(Carbon::now()->subDays(60)), 'body' => 'ancient'])->assertCreated();
        $this->postJson($url, ['client_id' => 'not-a-uuid', 'body' => 'x'])->assertStatus(422)->assertJsonValidationErrors('client_id');
        $this->postJson($url, ['id' => 'not-a-uuid', 'body' => 'x'])->assertStatus(422)->assertJsonValidationErrors('client_id');

        $message = $this->say($channel, $alice, 'to edit');
        $this->patchJson("/api/chat/messages/{$message->id}", ['client_id' => $this->newId(), 'body' => 'x'])->assertStatus(422);
        $this->patchJson("/api/chat/messages/{$message->id}", ['id' => $this->newId(), 'body' => 'x'])->assertStatus(422);
    }

    public function test_a_reply_and_an_edit_work_with_a_client_id(): void
    {
        $alice = $this->makeUser();
        $channel = $this->makeChannel($alice);
        $root = $this->say($channel, $alice, 'root');
        $id = $this->newId();

        $this->actingAsUser($alice)->postJson("/api/chat/channels/{$channel->id}/messages", ['client_id' => $id, 'body' => 'reply', 'parent_id' => $root->id])
            ->assertCreated()->assertJsonPath('data.parent_id', $root->id);
        $this->assertSame(1, (int) $root->fresh()->reply_count);
        $id = (string) Message::query()->where('client_id', $id)->value('id');

        // The same edit sent twice leaves the same message.
        $this->patchJson("/api/chat/messages/{$id}", ['body' => 'edited'])->assertOk();
        $this->patchJson("/api/chat/messages/{$id}", ['body' => 'edited'])->assertOk()->assertJsonPath('data.body', 'edited');
    }

    public function test_a_catch_up_returns_what_was_written_or_changed_since_a_point(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob);
        $old = $this->say($channel, $alice, 'old');
        $edited = $this->say($channel, $alice, 'to edit');
        $deleted = $this->say($channel, $alice, 'to delete');
        Message::query()->whereKey([$old->id, $edited->id, $deleted->id])->update(['updated_at' => Carbon::now()->subHour()]);
        $since = Message::query()->findOrFail($old->id)->updated_at->copy()->addMinutes(30)->toJSON();

        $this->actingAsUser($alice);
        $this->patchJson("/api/chat/messages/{$edited->id}", ['body' => 'edited'])->assertOk();
        $this->deleteJson("/api/chat/messages/{$deleted->id}")->assertOk();
        $reply = $this->say($channel, $bob, 'a reply', $old->id);

        $url = "/api/chat/channels/{$channel->id}/messages";
        $this->actingAsUser($bob);
        $page = $this->getJson($url.'?'.http_build_query(['changed_since' => $since]))->assertOk()->assertJsonPath('meta.has_more', false);

        $ids = collect($page->json('data'))->pluck('id')->all();
        // Replies are part of the catch-up, the untouched message is not; a deleted one arrives emptied.
        $this->assertEqualsCanonicalizing([$edited->id, $deleted->id, $reply->id], $ids);
        $this->assertNull(collect($page->json('data'))->firstWhere('id', $deleted->id)['body']);
        $this->assertNotNull(collect($page->json('data'))->first()['updated_at']);
    }

    public function test_a_catch_up_is_paged_by_change_then_id_without_losing_a_tie(): void
    {
        $alice = $this->makeUser();
        $channel = $this->makeChannel($alice);
        $same = Carbon::now()->subMinutes(5)->startOfSecond();
        $ids = [];
        foreach (range(1, 5) as $n) {
            $ids[] = $this->say($channel, $alice, "m{$n}")->id;
        }
        Message::query()->whereKey($ids)->update(['updated_at' => $same]);
        sort($ids);

        $url = "/api/chat/channels/{$channel->id}/messages";
        $this->actingAsUser($alice);
        $since = Message::query()->findOrFail($ids[0])->updated_at->copy()->subSecond()->toJSON();

        $first = $this->getJson($url.'?'.http_build_query(['changed_since' => $since, 'limit' => 2]))->assertJsonPath('meta.has_more', true);
        $seen = collect($first->json('data'))->pluck('id')->all();
        $last = collect($first->json('data'))->last();

        while (true) {
            $next = $this->getJson($url.'?'.http_build_query(['changed_since' => $last['updated_at'], 'changed_after' => $last['id'], 'limit' => 2]))->assertOk();
            $seen = array_merge($seen, collect($next->json('data'))->pluck('id')->all());
            if (! $next->json('meta.has_more')) {
                break;
            }
            $last = collect($next->json('data'))->last();
        }

        $this->assertSame($ids, $seen);
    }

    public function test_a_catch_up_is_refused_to_somebody_who_left_the_channel(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob);
        $this->say($channel, $alice, 'secret');
        $url = "/api/chat/channels/{$channel->id}/messages?".http_build_query(['changed_since' => Carbon::now()->subDay()->toJSON()]);

        $this->actingAsUser($bob)->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/chat/channels')->assertJsonCount(1, 'data');

        $this->postJson("/api/chat/channels/{$channel->id}/leave")->assertNoContent();

        // What a device sweeps on: the channel is gone from the list and its messages are no longer served.
        $this->getJson('/api/chat/channels')->assertJsonCount(0, 'data');
        $this->getJson($url)->assertNotFound();
    }

    public function test_a_catch_up_cannot_be_mixed_with_a_page_cursor(): void
    {
        $alice = $this->makeUser();
        $channel = $this->makeChannel($alice);
        $url = "/api/chat/channels/{$channel->id}/messages?";

        $this->actingAsUser($alice);
        $this->getJson($url.http_build_query(['changed_since' => Carbon::now()->toJSON(), 'before' => $this->newId()]))->assertStatus(422);
        $this->getJson($url.http_build_query(['changed_since' => 'yesterday-ish']))->assertStatus(422);
    }

    public function test_an_initial_page_can_say_where_the_next_catch_up_starts(): void
    {
        $alice = $this->makeUser();
        $channel = $this->makeChannel($alice);
        $url = "/api/chat/channels/{$channel->id}/messages";

        $this->actingAsUser($alice)->getJson($url.'?with_cursor=1')->assertOk()->assertJsonPath('meta.cursor', null);
        $this->getJson($url)->assertJsonMissingPath('meta.cursor');

        $first = $this->say($channel, $alice, 'first');
        $page = $this->getJson($url.'?with_cursor=1')->assertOk()->assertJsonPath('meta.cursor.id', $first->id);
        $cursor = $page->json('meta.cursor');

        // Nothing after the cursor yet; then a new message and an edit of the first one are.
        $this->getJson($url.'?'.http_build_query(['changed_since' => $cursor['updated_at'], 'changed_after' => $cursor['id']]))->assertJsonCount(0, 'data');
        $second = $this->say($channel, $alice, 'second');
        $this->getJson($url.'?'.http_build_query(['changed_since' => $cursor['updated_at'], 'changed_after' => $cursor['id']]))
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second->id);
    }
}
