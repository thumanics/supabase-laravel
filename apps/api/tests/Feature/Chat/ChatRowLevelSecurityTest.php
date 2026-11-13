<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Models\Chat\Channel;
use App\Models\Chat\Member;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * The row policies and guards of the chat tables, in direct SQL under
 * `SET LOCAL ROLE authenticated` + claims (Rls::asUser), without any
 * controller in the way: the database alone must hold the rules.
 */
class ChatRowLevelSecurityTest extends ChatTestCase
{
    public function test_every_chat_table_has_row_level_security_enabled_and_nothing_for_anon(): void
    {
        foreach (['chat_channels', 'chat_members', 'chat_reads', 'chat_messages'] as $table) {
            $this->assertTrue(
                (bool) DB::selectOne('select relrowsecurity as on from pg_class where oid = ?::regclass', [$table])->on,
                "{$table} has no row level security",
            );
            $this->assertFalse(
                (bool) DB::selectOne("select has_table_privilege('anon', ?, 'select') as allowed", [$table])->allowed,
                "anon may read {$table}",
            );
        }
    }

    public function test_an_account_only_reads_the_channels_it_is_a_member_of_and_the_public_ones(): void
    {
        $owner = $this->makeUser();
        $alice = $this->makeUser();
        $outsider = $this->makeUser();
        $private = $this->makeChannel($owner, Channel::TYPE_PRIVATE, $alice);
        $public = $this->makeChannel($owner);
        $this->say($private, $owner, 'private talk');
        $this->say($public, $owner, 'public talk');
        $direct = $this->direct($owner, $alice);
        $this->say($direct, $owner, 'between us');

        $this->assertEqualsCanonicalizing([$private->id, $public->id, $direct->id], $this->visible($alice, 'chat_channels', 'id'));
        $this->assertEqualsCanonicalizing(['private talk', 'public talk', 'between us'], $this->visible($owner, 'chat_messages', 'body'));
        $this->assertEqualsCanonicalizing(['private talk', 'between us'], $this->visible($alice, 'chat_messages', 'body'));

        // A public channel is listed, its messages are for its members.
        $this->assertSame([$public->id], $this->visible($outsider, 'chat_channels', 'id'));
        $this->assertSame([], $this->visible($outsider, 'chat_messages', 'body'));
        $this->assertSame([$public->id], array_values(array_unique($this->visible($outsider, 'chat_members', 'channel_id'))));
        $this->assertSame([], $this->visible($outsider, 'chat_reads', 'channel_id'));
    }

    public function test_nobody_writes_in_a_channel_they_are_not_a_member_of_nor_in_somebody_elses_name(): void
    {
        $owner = $this->makeUser();
        $alice = $this->makeUser();
        $outsider = $this->makeUser();
        $channel = $this->makeChannel($owner, Channel::TYPE_PRIVATE, $alice);

        $this->assertRefused(fn () => $this->insertMessage($outsider, $channel, $outsider));
        $this->assertRefused(fn () => $this->insertMessage($alice, $channel, $owner));
        $this->assertRefused(fn () => Rls::asUser($outsider, fn () => DB::table('chat_members')->insert(
            ['channel_id' => $channel->id, 'user_id' => $outsider->id, 'role' => 'member'],
        )));
        // Joining a public channel is allowed, but never as owner.
        $public = $this->makeChannel($owner);
        $this->assertRefused(fn () => Rls::asUser($outsider, fn () => DB::table('chat_members')->insert(
            ['channel_id' => $public->id, 'user_id' => $outsider->id, 'role' => 'owner'],
        )));

        $this->insertMessage($alice, $channel, $alice);
        $this->assertSame(1, DB::table('chat_messages')->count());
    }

    public function test_a_member_cannot_promote_itself_nor_rewrite_or_hard_delete_a_message(): void
    {
        $owner = $this->makeUser();
        $moderator = $this->makeUser();
        $alice = $this->makeUser();
        $channel = $this->makeChannel($owner, Channel::TYPE_PUBLIC, $alice);
        $this->addMember($channel, $moderator, Member::ROLE_MODERATOR);
        $message = $this->say($channel, $alice, 'original');

        // No policy lets a plain member (or a moderator) change a role: no row is touched.
        $this->assertSame(0, Rls::asUser($alice, fn () => DB::table('chat_members')->where('user_id', $alice->id)->update(['role' => 'owner'])));
        $this->assertSame(0, Rls::asUser($moderator, fn () => DB::table('chat_members')->where('user_id', $moderator->id)->update(['role' => 'owner'])));

        // A moderator reaches the row (it may delete or pin it) but the guard keeps the text.
        $this->assertRefused(fn () => Rls::asUser($moderator, fn () => DB::table('chat_messages')->where('id', $message->id)->update(['body' => 'rewritten'])));
        // Columns maintained by the database are not writable, and there is no DELETE at all.
        $this->assertRefused(fn () => Rls::asUser($alice, fn () => DB::table('chat_messages')->where('id', $message->id)->update(['reply_count' => 99])));
        $this->assertRefused(fn () => Rls::asUser($alice, fn () => DB::table('chat_messages')->where('id', $message->id)->update(['channel_id' => $channel->id])));
        $this->assertRefused(fn () => Rls::asUser($owner, fn () => DB::table('chat_messages')->where('id', $message->id)->delete()));

        $this->assertSame('original', $message->fresh()->body);

        // The moderator's deletion empties the message.
        Rls::asUser($moderator, fn () => DB::table('chat_messages')->where('id', $message->id)->update(['deleted_at' => now()]));
        $this->assertNull($message->fresh()->body);
        $this->assertRefused(fn () => Rls::asUser($alice, fn () => DB::table('chat_messages')->where('id', $message->id)->update(['body' => 'back'])));
    }

    public function test_a_direct_conversation_is_only_made_by_the_function_and_stays_between_its_two_accounts(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $carl = $this->makeUser();

        $this->assertRefused(fn () => Rls::asUser($alice, fn () => DB::table('chat_channels')->insert(
            ['id' => (string) Str::uuid(), 'type' => 'direct', 'created_by' => $alice->id, 'direct_key' => 'x'],
        )));

        $direct = $this->direct($alice, $bob);

        $this->assertSame([], $this->visible($carl, 'chat_channels', 'id'));
        $this->assertRefused(fn () => Rls::asUser($alice, fn () => DB::table('chat_members')->insert(
            ['channel_id' => $direct->id, 'user_id' => $carl->id, 'role' => 'member'],
        )));
        $this->assertSame(0, Rls::asUser($alice, fn () => DB::table('chat_members')->where('channel_id', $direct->id)->delete()));
        $this->assertSame(0, Rls::asUser($alice, fn () => DB::table('chat_channels')->where('id', $direct->id)->delete()));
        $this->assertSame(2, DB::table('chat_members')->where('channel_id', $direct->id)->count());
    }

    public function test_the_profile_functions_only_expose_names(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser(['first_name' => 'Bob']);

        $row = Rls::asUser($alice, fn () => DB::selectOne('select * from chat.profiles(?::bigint[])', ['{'.$bob->id.'}']));
        $this->assertSame(['id', 'first_name', 'last_name', 'active'], array_keys((array) $row));

        // Under the same role the users table itself stays closed.
        $this->assertSame([$alice->id], Rls::asUser($alice, fn () => DB::table('users')->pluck('id')->all()));
        // And an anonymous caller gets nothing.
        $this->assertRefused(fn () => Rls::asAnonymous(fn () => DB::select('select * from chat.profiles(?::bigint[])', ['{'.$bob->id.'}'])));
    }

    private function direct(User $from, User $to): Channel
    {
        $id = Rls::asUser($from, fn () => DB::selectOne('select chat.open_direct(?) as id', [$to->id])->id);

        return Channel::query()->findOrFail($id);
    }

    /**
     * @return list<mixed>
     */
    private function visible(User $user, string $table, string $column): array
    {
        return Rls::asUser($user, fn () => DB::table($table)->pluck($column)->all());
    }

    private function insertMessage(User $as, Channel $channel, User $author): void
    {
        Rls::asUser($as, fn () => DB::table('chat_messages')->insert([
            'id' => (string) Str::uuid7(),
            'channel_id' => $channel->id,
            'user_id' => $author->id,
            'body' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    /**
     * The database refuses: privilege, row policy or guard (SQLSTATE 42501).
     */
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
