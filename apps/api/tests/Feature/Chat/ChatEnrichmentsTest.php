<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Models\Chat\Channel;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\User;
use App\Notifications\UserSpecificNotification;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use SupabaseLaravel\Realtime\Events\PostgresChange;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * Enrichments of the chat: attachments through packages/storage, mentions
 * and their notification, emoji reactions, pinned messages, search.
 */
class ChatEnrichmentsTest extends ChatTestCase
{
    private const BUCKET = 'chat-attachments';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('supabase-storage.disk'));
        Notification::fake();
    }

    // ---- Attachments -------------------------------------------------------

    public function test_a_member_attaches_a_file_uploaded_to_the_folder_of_the_channel(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob);

        $this->actingAsUser($alice);
        $this->upload("{$channel->id}/notes.txt", 'meeting notes')->assertOk();

        $this->postJson("/api/chat/channels/{$channel->id}/messages", [
            'attachments' => [['bucket' => self::BUCKET, 'path' => "{$channel->id}/notes.txt", 'name' => 'Notes.txt', 'size' => 1, 'type' => 'image/png']],
        ])
            ->assertCreated()
            ->assertJsonPath('data.body', null)
            ->assertJsonPath('data.attachments.0.path', "{$channel->id}/notes.txt")
            ->assertJsonPath('data.attachments.0.name', 'Notes.txt')
            // Size and type come from the stored object, not from the request.
            ->assertJsonPath('data.attachments.0.size', 13)
            ->assertJsonPath('data.attachments.0.type', 'text/plain');

        // The other member of the channel downloads it through /storage/v1.
        $this->actingAsUser($bob)->get('/storage/v1/object/authenticated/'.self::BUCKET."/{$channel->id}/notes.txt")
            ->assertOk();
    }

    public function test_an_attachment_is_readable_by_the_members_of_its_channel_only(): void
    {
        $alice = $this->makeUser();
        $outsider = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PRIVATE);
        $public = $this->makeChannel($alice);

        $this->actingAsUser($alice)->upload("{$channel->id}/secret.txt", 'secret')->assertOk();

        $this->actingAsUser($outsider);
        $this->get('/storage/v1/object/authenticated/'.self::BUCKET."/{$channel->id}/secret.txt")->assertNotFound();
        // Nor may an outsider drop a file into a channel it is not in: not
        // a private one, not a public one it has not joined, not the root.
        $this->upload("{$channel->id}/intruder.txt", 'x')->assertForbidden();
        $this->upload("{$public->id}/intruder.txt", 'x')->assertForbidden();
        $this->upload('loose.txt', 'x')->assertForbidden();

        $visible = Rls::asUser($outsider, fn () => DB::table('storage_objects')->where('bucket_id', self::BUCKET)->count());
        $this->assertSame(0, $visible);
    }

    public function test_an_attachment_must_be_the_senders_file_in_the_folder_of_that_channel(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PUBLIC, $bob);
        $other = $this->makeChannel($alice, Channel::TYPE_PUBLIC, $bob);
        $url = "/api/chat/channels/{$channel->id}/messages";

        $this->actingAsUser($alice);
        $this->upload("{$channel->id}/mine.txt", 'mine')->assertOk();
        $this->upload("{$other->id}/elsewhere.txt", 'elsewhere')->assertOk();

        $this->postJson($url, ['attachments' => [['bucket' => self::BUCKET, 'path' => "{$other->id}/elsewhere.txt"]]])
            ->assertJsonValidationErrors('attachments.0');
        $this->postJson($url, ['attachments' => [['bucket' => self::BUCKET, 'path' => "{$channel->id}/missing.txt"]]])
            ->assertJsonValidationErrors('attachments.0');
        $this->postJson($url, ['attachments' => [['bucket' => 'avatars', 'path' => "{$channel->id}/mine.txt"]]])
            ->assertJsonValidationErrors('attachments.0');
        $this->postJson($url, ['attachments' => array_fill(0, 6, ['bucket' => self::BUCKET, 'path' => "{$channel->id}/mine.txt"])])
            ->assertJsonValidationErrors('attachments');
        $this->postJson($url, [])->assertJsonValidationErrors('body');

        // Bob sees Alice's file but cannot post it as his own.
        $this->actingAsUser($bob)->postJson($url, ['attachments' => [['bucket' => self::BUCKET, 'path' => "{$channel->id}/mine.txt"]]])
            ->assertJsonValidationErrors('attachments.0');

        $this->assertSame(0, Message::query()->count());
    }

    // ---- Mentions ----------------------------------------------------------

    public function test_mentioned_members_are_stored_and_notified_once_the_message_is_committed(): void
    {
        $alice = $this->makeUser(['first_name' => 'Alice', 'last_name' => 'Martin']);
        $bob = $this->makeUser();
        $carl = $this->makeUser();
        $outsider = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob, $carl);
        $channel->update(['name' => 'projet']);

        $id = $this->actingAsUser($alice)->postJson("/api/chat/channels/{$channel->id}/messages", [
            'body' => '@Bob can you check?',
            'mentions' => [$bob->id, $outsider->id, $alice->id],
        ])
            ->assertCreated()
            ->assertJsonPath('data.mentions', [$bob->id])
            ->json('data.id');

        Notification::assertSentTo($bob, UserSpecificNotification::class, function (UserSpecificNotification $notification) use ($channel, $id): bool {
            $this->assertSame('chat', $notification->payloadData['notification_type']);
            $this->assertSame($channel->id, $notification->payloadData['conversation_id']);
            $this->assertSame($id, $notification->payloadData['message_id']);
            $this->assertStringContainsString('Alice Martin', $notification->payloadData['message']);
            $this->assertStringContainsString('#projet', $notification->payloadData['message']);

            return true;
        });
        Notification::assertNotSentTo([$alice, $carl, $outsider], UserSpecificNotification::class);

        // An edit only tells the accounts it adds.
        $this->patchJson("/api/chat/messages/{$id}", ['body' => '@Bob @Carl', 'mentions' => [$bob->id, $carl->id]])
            ->assertOk()
            ->assertJsonPath('data.mentions', [$bob->id, $carl->id]);

        Notification::assertSentToTimes($bob, UserSpecificNotification::class, 1);
        Notification::assertSentToTimes($carl, UserSpecificNotification::class, 1);
    }

    public function test_a_refused_message_notifies_nobody(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PUBLIC, $bob);

        $this->actingAsUser($alice)->postJson("/api/chat/channels/{$channel->id}/messages", [
            'body' => 'x', 'mentions' => [$bob->id], 'parent_id' => '0190a000-0000-7000-8000-000000000000',
        ])->assertJsonValidationErrors('parent_id');

        Notification::assertNothingSent();
    }

    // ---- Reactions ---------------------------------------------------------

    public function test_a_member_toggles_an_emoji_reaction_and_the_message_carries_the_summary(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $outsider = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob);
        $message = $this->say($channel, $alice);
        $url = "/api/chat/messages/{$message->id}/reactions";

        $this->actingAsUser($alice)->postJson($url, ['emoji' => '👍'])->assertOk()->assertJsonPath('data.reactions', ['👍' => [$alice->id]]);
        $this->actingAsUser($bob)->postJson($url, ['emoji' => '👍'])->assertOk()->assertJsonPath('data.reactions', ['👍' => [$alice->id, $bob->id]]);
        $this->postJson($url, ['emoji' => '🎉'])->assertOk()->assertJsonCount(2, 'data.reactions');
        $this->postJson($url, ['emoji' => '👍'])->assertOk()->assertJsonPath('data.reactions', ['🎉' => [$bob->id], '👍' => [$alice->id]]);

        $this->postJson($url, ['emoji' => 'hello'])->assertJsonValidationErrors('emoji');
        $this->postJson($url, ['emoji' => '<b>'])->assertJsonValidationErrors('emoji');
        $this->postJson($url, [])->assertJsonValidationErrors('emoji');

        $this->actingAsUser($outsider)->postJson($url, ['emoji' => '👍'])->assertNotFound();
        $this->assertSame(2, DB::table('chat_reactions')->count());
    }

    public function test_reactions_are_guarded_by_the_database(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $outsider = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob);
        $elsewhere = $this->makeChannel($outsider, Channel::TYPE_PRIVATE);
        $message = $this->say($channel, $alice);
        $row = fn (User $as, array $overrides = []): array => $overrides + [
            'message_id' => $message->id, 'channel_id' => $channel->id, 'user_id' => $as->id, 'emoji' => '👍',
        ];

        $this->assertRefused(fn () => Rls::asUser($outsider, fn () => DB::table('chat_reactions')->insert($row($outsider))));
        // Claiming a channel of one's own does not help: the trigger takes it from the message.
        $this->assertRefused(fn () => Rls::asUser($outsider, fn () => DB::table('chat_reactions')->insert($row($outsider, ['channel_id' => $elsewhere->id]))));
        $this->assertRefused(fn () => Rls::asUser($bob, fn () => DB::table('chat_reactions')->insert($row($alice))));

        Rls::asUser($bob, fn () => DB::table('chat_reactions')->insert($row($bob)));
        $this->assertSame(['👍' => [$bob->id]], $message->fresh()->reactions);

        // Nobody removes somebody else's reaction, nor writes the summary.
        $this->assertSame(0, Rls::asUser($alice, fn () => DB::table('chat_reactions')->delete()));
        $this->assertSame([], Rls::asUser($outsider, fn () => DB::table('chat_reactions')->pluck('id')->all()));
    }

    public function test_a_reaction_is_broadcast_as_an_update_of_its_message(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $channel = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob);
        $message = $this->say($channel, $alice);
        config(['realtime.user_provider' => 'users']);
        app(SubscriptionStore::class)->record($alice->id, 'chat_messages', '1000.1');
        Realtime::drain();
        Event::fake([PostgresChange::class]);

        $this->actingAsUser($bob)->postJson("/api/chat/messages/{$message->id}/reactions", ['emoji' => '👍'])->assertOk();
        Realtime::drain();

        Event::assertDispatched(PostgresChange::class, fn (PostgresChange $event): bool => $event->type() === 'UPDATE'
            && $event->payload['record']['id'] === $message->id
            && $event->payload['record']['reactions'] === ['👍' => [$bob->id]]
            && $event->channelNames() === ["private-realtime.user.{$alice->id}"]);
    }

    // ---- Pins --------------------------------------------------------------

    public function test_owners_and_moderators_pin_messages_and_members_list_them(): void
    {
        $owner = $this->makeUser();
        $moderator = $this->makeUser();
        $member = $this->makeUser();
        $channel = $this->makeChannel($owner, Channel::TYPE_PUBLIC, $member);
        $this->addMember($channel, $moderator, Member::ROLE_MODERATOR);
        $message = $this->say($channel, $member, 'keep this');
        $this->say($channel, $member, 'not this');

        $this->actingAsUser($member)->postJson("/api/chat/messages/{$message->id}/pin")->assertForbidden();

        $this->actingAsUser($moderator)->postJson("/api/chat/messages/{$message->id}/pin")
            ->assertOk()
            ->assertJsonPath('data.pinned_by', $moderator->id)
            // Pinning somebody else's message leaves its text alone.
            ->assertJsonPath('data.body', 'keep this');

        $this->actingAsUser($member)->getJson("/api/chat/channels/{$channel->id}/pins")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $message->id);

        $this->actingAsUser($owner)->deleteJson("/api/chat/messages/{$message->id}/pin")->assertOk()->assertJsonPath('data.pinned_at', null);
        $this->getJson("/api/chat/channels/{$channel->id}/pins")->assertJsonCount(0, 'data');
        $this->actingAsUser($this->makeUser())->getJson("/api/chat/channels/{$channel->id}/pins")->assertForbidden();
    }

    // ---- Search ------------------------------------------------------------

    public function test_the_search_only_finds_messages_of_the_callers_channels(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $mine = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob);
        $other = $this->makeChannel($alice, Channel::TYPE_PRIVATE, $bob);
        $hidden = $this->makeChannel($alice, Channel::TYPE_PRIVATE);
        $this->say($mine, $alice, 'The Budget is ready');
        $this->say($other, $alice, 'budget 100% done');
        $this->say($hidden, $alice, 'secret budget');
        $deleted = $this->say($mine, $alice, 'old budget');
        $deleted->forceFill(['deleted_at' => now()])->save();

        $this->actingAsUser($bob);
        $this->getJson('/api/chat/search?q=budget')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/chat/search?q=BUDGET&channel={$mine->id}")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.body', 'The Budget is ready');
        // The term is text, not a pattern.
        $this->getJson('/api/chat/search?q='.urlencode('100%'))->assertJsonCount(1, 'data');
        $this->getJson('/api/chat/search?q='.urlencode('%%'))->assertJsonCount(0, 'data');
        $this->getJson("/api/chat/search?q=budget&channel={$hidden->id}")->assertNotFound();
        $this->getJson('/api/chat/search?q=b')->assertJsonValidationErrors('q');
    }

    private function upload(string $path, string $content): TestResponse
    {
        return $this->post('/storage/v1/object/'.self::BUCKET."/{$path}", [
            'file' => UploadedFile::fake()->createWithContent(basename($path), $content),
        ], ['Accept' => 'application/json']);
    }

    private function assertRefused(callable $write): void
    {
        try {
            DB::transaction($write);
            $this->fail('The database accepted a write it should refuse.');
        } catch (QueryException $exception) {
            $this->assertSame('42501', (string) $exception->getCode(), $exception->getMessage());
        }
    }
}
