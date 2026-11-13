<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Enrichments of the chat (phase 10): emoji reactions and attachments.
 *
 * Reactions
 * - chat_reactions: one row per (message, account, emoji). A member of the
 *   channel adds its own reaction and removes it; nobody reacts in somebody
 *   else's name. The channel of the row is copied from the message by a
 *   trigger, so the policy never trusts the caller for it.
 * - chat_messages.reactions (`{"👍": [3, 7]}`) is rebuilt by a trigger
 *   after each change: the message row is updated, which is what the
 *   realtime outbox broadcasts. Clients never read chat_reactions.
 *
 * Attachments (packages/storage)
 * - a private bucket `chat-attachments` open to member uploads;
 * - objects are named `{channel id}/…`: a RESTRICTIVE policy only lets a
 *   member of that channel write there, and a SELECT policy lets every
 *   member of the channel read what was posted in it (the default storage
 *   policies only know the owner of an object). Same idea as the "one
 *   folder per user" example of the storage README.
 *
 * Reversible: down() drops the policies, the functions and the table; the
 * bucket is removed only if it is empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_reactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('message_id')->constrained('chat_messages')->cascadeOnDelete();
            $table->foreignUuid('channel_id')->constrained('chat_channels')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('emoji', 32);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['message_id', 'user_id', 'emoji']);
        });

        if (! $this->isPostgres()) {
            return;
        }

        Rls::assertConnectionRoleKeepsEveryRow(['chat_reactions'], 'the chat jobs and console commands');

        $this->createReactionTriggers();

        Rls::expose('chat_reactions', [$this->role('authenticated')], ['select', 'insert', 'delete']);
        Rls::enable('chat_reactions');

        foreach ($this->reactionPolicies() as $policy) {
            $policy->create();
        }

        if (Schema::hasTable('storage_buckets') && Schema::hasTable('storage_objects')) {
            $this->createAttachmentBucket();
            $this->createAttachmentFunctions();

            foreach ($this->attachmentPolicies() as $policy) {
                $policy->create();
            }
        }
    }

    public function down(): void
    {
        if ($this->isPostgres() && Schema::hasTable('storage_objects')) {
            foreach ($this->attachmentPolicies() as $policy) {
                Rls::dropPolicy($policy->table(), $policy->name());
            }

            DB::statement('drop function if exists chat.is_attachment_of_member(text, text)');

            $bucket = $this->bucket();
            if (DB::table('storage_objects')->where('bucket_id', $bucket)->doesntExist()) {
                DB::table('storage_buckets')->where('id', $bucket)->delete();
            }
        }

        Schema::dropIfExists('chat_reactions');

        if ($this->isPostgres()) {
            DB::statement('drop function if exists chat.guard_reaction() cascade');
            DB::statement('drop function if exists chat.reactions_changed() cascade');
        }
    }

    /**
     * @return list<PolicyBuilder>
     */
    private function reactionPolicies(): array
    {
        $authenticated = $this->role('authenticated');
        $uid = '(select auth.uid())';

        return [
            Rls::policy('chat_reactions', 'chat_reactions_select_member')
                ->for('select')->to($authenticated)->using('chat.is_member(channel_id)'),
            Rls::policy('chat_reactions', 'chat_reactions_insert_own')
                ->for('insert')->to($authenticated)->withCheck("user_id = {$uid} and chat.is_member(channel_id)"),
            Rls::policy('chat_reactions', 'chat_reactions_delete_own')
                ->for('delete')->to($authenticated)->using("user_id = {$uid}"),
            Rls::policy('chat_reactions', 'chat_reactions_service_role')
                ->for('all')->to($this->role('service'))->usingAndCheck('true'),
        ];
    }

    /**
     * @return list<PolicyBuilder>
     */
    private function attachmentPolicies(): array
    {
        $authenticated = $this->role('authenticated');
        $bucket = Sql::literal($this->bucket());
        $inChannelOfMember = 'chat.is_attachment_of_member(bucket_id, name)';
        $elsewhereOrMember = "bucket_id <> {$bucket} or {$inChannelOfMember}";

        return [
            Rls::policy('storage_objects', 'chat_attachments_select_member')
                ->for('select')->to($authenticated)->using($inChannelOfMember),
            Rls::policy('storage_objects', 'chat_attachments_insert_member')
                ->restrictive()->for('insert')->to($authenticated)->withCheck($elsewhereOrMember),
            Rls::policy('storage_objects', 'chat_attachments_update_member')
                ->restrictive()->for('update')->to($authenticated)->usingAndCheck($elsewhereOrMember),
        ];
    }

    private function createReactionTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            -- The channel of a reaction is the channel of its message; a
            -- deleted or invisible message takes no reaction.
            create or replace function chat.guard_reaction() returns trigger
            language plpgsql set search_path = public, pg_temp as $$
            begin
                select m.channel_id into new.channel_id
                from chat_messages m where m.id = new.message_id and m.deleted_at is null;
                if not found then
                    raise exception 'This message takes no reaction.' using errcode = '42501';
                end if;
                return new;
            end;
            $$;

            create or replace function chat.reactions_changed() returns trigger
            language plpgsql security definer set search_path = public, pg_temp as $$
            declare
                target uuid := coalesce(new.message_id, old.message_id);
            begin
                update chat_messages set reactions = coalesce((
                    select jsonb_object_agg(r.emoji, r.users)
                    from (
                        select emoji, jsonb_agg(user_id order by created_at, id) as users
                        from chat_reactions where message_id = target group by emoji
                    ) r
                ), '{}'::jsonb)
                where id = target;
                return null;
            end;
            $$;

            create trigger chat_reactions_guard before insert on chat_reactions
                for each row execute function chat.guard_reaction();
            create trigger chat_reactions_changed after insert or delete on chat_reactions
                for each row execute function chat.reactions_changed();
            SQL);
    }

    private function createAttachmentBucket(): void
    {
        DB::table('storage_buckets')->insertOrIgnore([
            'id' => $this->bucket(),
            'name' => $this->bucket(),
            'owner_id' => null,
            'public' => false,
            'allow_member_uploads' => true,
            'file_size_limit' => (int) config('chat.attachments.max_size', 10 * 1024 * 1024),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createAttachmentFunctions(): void
    {
        $authenticated = $this->role('authenticated');
        $service = $this->role('service');
        $bucket = Sql::literal($this->bucket());

        DB::unprepared(<<<SQL
            -- True for an object of the chat bucket whose first folder is a
            -- channel the caller is a member of.
            create or replace function chat.is_attachment_of_member(bucket text, object_name text) returns boolean
            language sql stable security definer set search_path = public, pg_temp as \$\$
                select bucket = {$bucket}
                    and split_part(object_name, '/', 1) ~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\$'
                    and exists (
                        select 1 from chat_members m
                        where m.channel_id::text = split_part(object_name, '/', 1) and m.user_id = auth.uid()
                    );
            \$\$;

            revoke all on function chat.is_attachment_of_member(text, text) from public;
            grant execute on function chat.is_attachment_of_member(text, text) to "{$authenticated}", "{$service}";
            SQL);
    }

    private function bucket(): string
    {
        return (string) config('chat.attachments.bucket', 'chat-attachments');
    }

    private function role(string $key): string
    {
        return (string) config("rls.roles.{$key}", $key === 'service' ? 'service_role' : $key);
    }

    private function isPostgres(): bool
    {
        return Schema::getConnection()->getDriverName() === 'pgsql';
    }
};
