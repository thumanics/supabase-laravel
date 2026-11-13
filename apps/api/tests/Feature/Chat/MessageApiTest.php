<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Models\Chat\Channel;
use App\Models\Chat\Member;
use App\Models\Chat\Message;

/**
 * Messages: sending, history pages, threads, editing, deleting, unread
 * counts and the read marker, rate limit.
 */
class MessageApiTest extends ChatTestCase
{
    public function test_a_message_quotes_another_message_of_the_same_channel(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PUBLIC, $bob);
        $elsewhere = $this->makeChannel($alice, Channel::TYPE_PUBLIC);
        $url = "/api/chat/channels/{$channel->id}/messages";

        $first = $this->actingAsUser($alice)->postJson($url, ['body' => 'Shall we ship on Friday?'])->assertCreated()->json('data.id');
        $other = $this->postJson("/api/chat/channels/{$elsewhere->id}/messages", ['body' => 'unrelated'])->assertCreated()->json('data.id');

        $this->actingAsUser($bob)->postJson($url, ['body' => 'Yes', 'reply_to_id' => $first])
            ->assertCreated()
            ->assertJsonPath('data.reply_to_id', $first)
            ->assertJsonPath('data.reply_to.body', 'Shall we ship on Friday?')
            ->assertJsonPath('data.reply_to.user_id', $alice->id)
            ->assertJsonPath('data.parent_id', null);

        $this->postJson($url, ['body' => 'No', 'reply_to_id' => $other])->assertStatus(422);
    }

    public function test_a_member_sends_a_message_kept_as_plain_text(): void
    {
        $alice = $this->makeUser(['first_name' => 'Alice']);
        $channel = $this->makeChannel($alice);
        $html = '<img src=x onerror=alert(1)> <b>bold</b>';

        $this->actingAsUser($alice)->postJson("/api/chat/channels/{$channel->id}/messages", ['body' => "  {$html}\nline 2  "])
            ->assertCreated()
            ->assertJsonPath('data.body', "{$html}\nline 2")
            ->assertJsonPath('data.user_id', $alice->id)
            ->assertJsonPath('data.author.first_name', 'Alice')
            ->assertJsonPath('data.reply_count', 0)
            ->assertJsonPath('data.deleted_at', null);

        $this->assertNotNull($channel->fresh()->last_message_at);
    }

    public function test_a_message_is_validated(): void
    {
        $alice = $this->makeUser();
        $channel = $this->makeChannel($alice);
        $url = "/api/chat/channels/{$channel->id}/messages";

        $this->actingAsUser($alice);
        $this->postJson($url, [])->assertJsonValidationErrors('body');
        $this->postJson($url, ['body' => '   '])->assertJsonValidationErrors('body');
        $this->postJson($url, ['body' => str_repeat('a', 4001)])->assertJsonValidationErrors('body');
        $this->postJson($url, ['body' => 'x', 'parent_id' => 'nope'])->assertJsonValidationErrors('parent_id');
    }

    public function test_only_members_read_and_write_a_channel(): void
    {
        $owner = $this->makeUser();
        $outsider = $this->makeUser();
        $public = $this->makeChannel($owner);
        $private = $this->makeChannel($owner, Channel::TYPE_PRIVATE);
        $this->say($public, $owner);
        $message = $this->say($private, $owner);

        $this->actingAsUser($outsider);
        // Visible but not joined: 403. Invisible: 404.
        $this->getJson("/api/chat/channels/{$public->id}/messages")->assertForbidden();
        $this->postJson("/api/chat/channels/{$public->id}/messages", ['body' => 'hi'])->assertForbidden();
        $this->getJson("/api/chat/channels/{$private->id}/messages")->assertNotFound();
        $this->postJson("/api/chat/channels/{$private->id}/messages", ['body' => 'hi'])->assertNotFound();
        $this->patchJson("/api/chat/messages/{$message->id}", ['body' => 'hacked'])->assertNotFound();
        $this->deleteJson("/api/chat/messages/{$message->id}")->assertNotFound();
        $this->postJson("/api/chat/channels/{$private->id}/read")->assertNotFound();

        $this->assertSame(2, Message::query()->count());
    }

    public function test_history_is_paged_by_cursor_oldest_first(): void
    {
        $alice = $this->makeUser();
        $channel = $this->makeChannel($alice);
        $ids = [];
        foreach (range(1, 5) as $index) {
            $ids[] = $this->say($channel, $alice, "m{$index}")->id;
        }
        sort($ids);
        $url = "/api/chat/channels/{$channel->id}/messages";

        $this->actingAsUser($alice);

        $latest = $this->getJson("{$url}?limit=2")->assertOk()->assertJsonPath('meta.has_more', true);
        $this->assertSame([$ids[3], $ids[4]], array_column($latest->json('data'), 'id'));

        $older = $this->getJson("{$url}?limit=2&before={$ids[3]}")->assertOk()->assertJsonPath('meta.has_more', true);
        $this->assertSame([$ids[1], $ids[2]], array_column($older->json('data'), 'id'));

        $oldest = $this->getJson("{$url}?limit=2&before={$ids[1]}")->assertOk()->assertJsonPath('meta.has_more', false);
        $this->assertSame([$ids[0]], array_column($oldest->json('data'), 'id'));

        $newer = $this->getJson("{$url}?after={$ids[2]}")->assertOk();
        $this->assertSame([$ids[3], $ids[4]], array_column($newer->json('data'), 'id'));

        $this->getJson("{$url}?limit=500")->assertJsonValidationErrors('limit');
        $this->getJson("{$url}?before={$ids[1]}&after={$ids[1]}")->assertJsonValidationErrors('before');
    }

    public function test_replies_live_in_the_thread_of_a_top_level_message_of_the_same_channel(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PUBLIC, $bob);
        $elsewhere = $this->makeChannel($alice, Channel::TYPE_PUBLIC, $bob);
        $root = $this->say($channel, $alice, 'root');
        $foreign = $this->say($elsewhere, $alice, 'other channel');
        $url = "/api/chat/channels/{$channel->id}/messages";

        $this->actingAsUser($bob);
        $reply = $this->postJson($url, ['body' => 'reply', 'parent_id' => $root->id])
            ->assertCreated()
            ->assertJsonPath('data.parent_id', $root->id)
            ->json('data.id');

        $this->postJson($url, ['body' => 'nested', 'parent_id' => $reply])->assertJsonValidationErrors('parent_id');
        $this->postJson($url, ['body' => 'crossed', 'parent_id' => $foreign->id])->assertJsonValidationErrors('parent_id');

        $this->assertSame(1, $root->fresh()->reply_count);
        $this->assertNotNull($root->fresh()->last_reply_at);

        // The top level does not show replies; the thread does.
        $this->getJson($url)->assertJsonCount(1, 'data')->assertJsonPath('data.0.reply_count', 1);
        $this->getJson("{$url}?thread={$root->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $reply);

        $this->deleteJson("/api/chat/messages/{$reply}")->assertOk();
        $this->assertSame(0, $root->fresh()->reply_count);
    }

    public function test_only_the_author_edits_a_message(): void
    {
        $owner = $this->makeUser();
        $alice = $this->makeUser();
        $channel = $this->makeChannel($owner, Channel::TYPE_PUBLIC, $alice);
        $message = $this->say($channel, $alice, 'first');

        $this->actingAsUser($owner)->patchJson("/api/chat/messages/{$message->id}", ['body' => 'rewritten'])->assertForbidden();

        $this->actingAsUser($alice)->patchJson("/api/chat/messages/{$message->id}", ['body' => 'second'])
            ->assertOk()
            ->assertJsonPath('data.body', 'second');
        $this->assertNotNull($message->fresh()->edited_at);
    }

    public function test_the_author_and_the_staff_delete_a_message_which_is_emptied_but_kept(): void
    {
        $owner = $this->makeUser();
        $moderator = $this->makeUser();
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($owner, Channel::TYPE_PUBLIC, $alice, $bob);
        $this->addMember($channel, $moderator, Member::ROLE_MODERATOR);
        $first = $this->say($channel, $alice, 'secret one');
        $second = $this->say($channel, $alice, 'secret two');

        $this->actingAsUser($bob)->deleteJson("/api/chat/messages/{$first->id}")->assertForbidden();

        $this->actingAsUser($alice)->deleteJson("/api/chat/messages/{$first->id}")
            ->assertOk()
            ->assertJsonPath('data.body', null);
        $this->actingAsUser($moderator)->deleteJson("/api/chat/messages/{$second->id}")->assertOk();

        $this->assertNull($first->fresh()->body);
        $this->assertNotNull($second->fresh()->deleted_at);

        // Deleted for good: no edit brings it back.
        $this->actingAsUser($alice)->patchJson("/api/chat/messages/{$first->id}", ['body' => 'back'])->assertForbidden();
        $this->getJson("/api/chat/channels/{$channel->id}/messages")->assertJsonCount(2, 'data');
    }

    public function test_unread_counts_follow_the_read_marker(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice);
        $this->say($channel, $alice, 'before bob joined');
        $this->addMember($channel, $bob);

        // History before the membership is not unread.
        $this->actingAsUser($bob)->getJson('/api/chat/channels')->assertJsonPath('data.0.unread_count', 0);

        $first = $this->say($channel, $alice, 'one');
        $second = $this->say($channel, $alice, 'two');
        $this->say($channel, $bob, 'mine does not count');
        $this->say($channel, $alice, 'a reply does not count', $first->id);

        $this->actingAsUser($bob);
        $this->getJson('/api/chat/channels')
            ->assertJsonPath('data.0.unread_count', 2)
            ->assertJsonPath('data.0.last_message.body', 'mine does not count');

        $this->postJson("/api/chat/channels/{$channel->id}/read", ['message_id' => $first->id])
            ->assertOk()
            ->assertJsonPath('data.last_read_message_id', $first->id);
        $this->getJson('/api/chat/channels')->assertJsonPath('data.0.unread_count', 1);

        $this->postJson("/api/chat/channels/{$channel->id}/read")->assertOk();
        $this->getJson('/api/chat/channels')->assertJsonPath('data.0.unread_count', 0);

        // The marker never moves back.
        $this->postJson("/api/chat/channels/{$channel->id}/read", ['message_id' => $second->id])->assertOk();
        $this->getJson('/api/chat/channels')->assertJsonPath('data.0.unread_count', 0);
    }

    public function test_sending_is_rate_limited_per_account(): void
    {
        config(['chat.messages.rate_limit' => 2]);
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PUBLIC, $bob);
        $url = "/api/chat/channels/{$channel->id}/messages";

        $this->actingAsUser($alice);
        $this->postJson($url, ['body' => '1'])->assertCreated();
        $this->postJson($url, ['body' => '2'])->assertCreated();
        $this->postJson($url, ['body' => '3'])->assertStatus(429);

        // Another account has its own budget.
        $this->actingAsUser($bob)->postJson($url, ['body' => '1'])->assertCreated();
    }
}
