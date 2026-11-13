<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;

/**
 * The chat (PROGRAMME.md, phase 10), first module built on the platform
 * bricks only: the routes of /api/chat run under the `rls` middleware and
 * the database decides who reads and writes what.
 *
 * Tables
 * - chat_channels: a `public` channel (listed, anybody joins), a `private`
 *   one (members only, joined by invitation) or a `direct` conversation
 *   between two accounts (one per pair, `direct_key`).
 * - chat_members: who is in a channel and as what (`owner`, `moderator`,
 *   `member`).
 * - chat_reads: read marker of a member (last message read); unread counts
 *   are derived from it. Created with the membership, at the latest
 *   message of the channel, and removed with it (trigger).
 * - chat_messages: text, optional thread (`parent_id`, one level), soft
 *   deletion, plus what the enrichments fill (attachments, mentions,
 *   reactions, pin).
 *
 * Rules (row policies, enforced whatever the path: /api/chat, Eloquent
 * under Rls::asUser(), direct SQL):
 * - an account reads a channel that is public or that it is a member of,
 *   and the members, messages and markers of the channels it is a member
 *   of only (members of a public channel are visible, as its directory
 *   shows their number);
 * - anybody creates a public or private channel and becomes its owner
 *   (trigger); a direct conversation is opened by chat.open_direct() only;
 * - owners and moderators rename a channel, owners delete it and change
 *   roles; owners and moderators add members; a member leaves, an owner
 *   removes anybody, a moderator removes plain members;
 * - a member posts in its own name; the author edits its message, the
 *   author, the owners and the moderators delete it (soft) or pin it.
 *
 * What a row policy cannot express (columns, parents) is held by triggers
 * that only constrain the `authenticated` role: frozen identity columns,
 * a moderator who cannot rewrite somebody else's text, counters written by
 * the database alone.
 *
 * chat.is_member() / chat.role_in() are SECURITY DEFINER on purpose: a
 * policy of chat_members that read chat_members would recurse.
 * chat.profiles() / chat.search_profiles() expose the names (and nothing
 * else) of the accounts: `users` only shows a member its own row.
 *
 * RLS is not FORCEd: the connection role (jobs, console) keeps every row.
 * Reversible: down() drops the tables, the functions and the schema.
 */
return new class extends Migration
{
    private const TABLES = ['chat_channels', 'chat_members', 'chat_reads', 'chat_messages'];

    private const UID = '(select auth.uid())';

    public function up(): void
    {
        Schema::create('chat_channels', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type', 20)->default('public');
            $table->string('name', 80)->nullable();
            $table->string('topic', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('direct_key', 64)->nullable()->unique();
            $table->timestampTz('last_message_at', 3)->nullable();
            $table->timestamps();
        });

        Schema::create('chat_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('channel_id')->constrained('chat_channels')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 20)->default('member');
            $table->timestamps();
            $table->unique(['channel_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('chat_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('channel_id')->constrained('chat_channels')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('parent_id')->nullable();
            $table->text('body')->nullable();
            $table->jsonb('attachments')->default('[]');
            $table->jsonb('mentions')->default('[]');
            $table->jsonb('reactions')->default('{}');
            $table->unsignedInteger('reply_count')->default(0);
            $table->timestampTz('last_reply_at', 3)->nullable();
            $table->timestampTz('edited_at', 3)->nullable();
            $table->timestampTz('pinned_at', 3)->nullable();
            $table->unsignedBigInteger('pinned_by')->nullable();
            $table->timestampTz('deleted_at', 3)->nullable();
            $table->timestampsTz(3);
            $table->index(['channel_id', 'id']);
            $table->index(['parent_id', 'id']);
        });

        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->foreign('parent_id')->references('id')->on('chat_messages')->cascadeOnDelete();
        });

        Schema::create('chat_reads', function (Blueprint $table): void {
            $table->foreignUuid('channel_id')->constrained('chat_channels')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('last_read_message_id')->nullable();
            $table->timestamps();
            $table->primary(['channel_id', 'user_id']);
        });

        if (! $this->isPostgres()) {
            return;
        }

        DB::statement("alter table chat_channels add constraint chat_channels_type_check check (type in ('public', 'private', 'direct'))");
        DB::statement("alter table chat_channels add constraint chat_channels_name_check check (type = 'direct' or (name is not null and length(btrim(name)) > 0))");
        DB::statement("alter table chat_members add constraint chat_members_role_check check (role in ('owner', 'moderator', 'member'))");
        DB::statement("create unique index chat_channels_name_unique on chat_channels (lower(name)) where type <> 'direct'");
        DB::statement('create index chat_messages_pinned_index on chat_messages (channel_id, pinned_at) where pinned_at is not null');

        Rls::assertConnectionRoleKeepsEveryRow(self::TABLES, 'the chat jobs and console commands');

        $this->createFunctions();
        $this->createTriggers();

        foreach ($this->grants() as $table => $privileges) {
            Rls::expose($table, [$this->role('authenticated')], $privileges);
        }

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }

        foreach ($this->policies() as $policy) {
            $policy->create();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_reads');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_members');
        Schema::dropIfExists('chat_channels');

        if ($this->isPostgres()) {
            DB::statement('drop schema if exists chat cascade');
        }
    }

    /**
     * Same privileges as config rls.grants.exposed (re-applied by
     * `rls:sync-grants`). A message is never hard-deleted by a user, and
     * the columns the database maintains are not writable at all.
     *
     * @return array<string, list<string>|array<int|string, mixed>>
     */
    private function grants(): array
    {
        return [
            'chat_channels' => ['select', 'insert', 'delete', 'update' => ['name', 'topic', 'type', 'updated_at']],
            'chat_members' => ['select', 'insert', 'delete', 'update' => ['role', 'updated_at']],
            'chat_reads' => ['select', 'insert', 'update', 'delete'],
            'chat_messages' => ['select', 'insert', 'update' => [
                'body', 'attachments', 'mentions', 'edited_at', 'pinned_at', 'pinned_by', 'deleted_at', 'updated_at',
            ]],
        ];
    }

    /**
     * @return list<PolicyBuilder>
     */
    private function policies(): array
    {
        $authenticated = $this->role('authenticated');
        $service = $this->role('service');
        $uid = self::UID;
        $staff = "chat.role_in(channel_id) in ('owner', 'moderator')";
        $publicChannel = "exists (select 1 from chat_channels c where c.id = channel_id and c.type = 'public')";
        $openChannel = "exists (select 1 from chat_channels c where c.id = channel_id and c.type <> 'direct')";

        $policies = [
            Rls::policy('chat_channels', 'chat_channels_select_visible')
                ->for('select')->to($authenticated)
                ->using("type = 'public' or chat.is_member(id) or created_by = {$uid}"),
            Rls::policy('chat_channels', 'chat_channels_insert_creator')
                ->for('insert')->to($authenticated)
                ->withCheck("type <> 'direct' and created_by = {$uid}"),
            Rls::policy('chat_channels', 'chat_channels_update_staff')
                ->for('update')->to($authenticated)
                ->usingAndCheck("type <> 'direct' and chat.role_in(id) in ('owner', 'moderator')"),
            Rls::policy('chat_channels', 'chat_channels_delete_owner')
                ->for('delete')->to($authenticated)
                ->using("type <> 'direct' and chat.role_in(id) = 'owner'"),

            Rls::policy('chat_members', 'chat_members_select_visible')
                ->for('select')->to($authenticated)
                ->using("chat.is_member(channel_id) or {$publicChannel}"),
            Rls::policy('chat_members', 'chat_members_insert_join_public')
                ->for('insert')->to($authenticated)
                ->withCheck("user_id = {$uid} and role = 'member' and {$publicChannel}"),
            Rls::policy('chat_members', 'chat_members_insert_by_staff')
                ->for('insert')->to($authenticated)
                ->withCheck("role = 'member' and {$staff} and {$openChannel}"),
            Rls::policy('chat_members', 'chat_members_update_owner')
                ->for('update')->to($authenticated)
                ->usingAndCheck("chat.role_in(channel_id) = 'owner' and {$openChannel}"),
            Rls::policy('chat_members', 'chat_members_delete_leave_or_staff')
                ->for('delete')->to($authenticated)
                ->using("{$openChannel} and (user_id = {$uid} or chat.role_in(channel_id) = 'owner' or (chat.role_in(channel_id) = 'moderator' and role = 'member'))"),

            Rls::policy('chat_reads', 'chat_reads_own')
                ->for('all')->to($authenticated)
                ->usingAndCheck("user_id = {$uid} and chat.is_member(channel_id)"),

            Rls::policy('chat_messages', 'chat_messages_select_member')
                ->for('select')->to($authenticated)
                ->using('chat.is_member(channel_id)'),
            Rls::policy('chat_messages', 'chat_messages_insert_author')
                ->for('insert')->to($authenticated)
                ->withCheck("user_id = {$uid} and chat.is_member(channel_id)"),
            Rls::policy('chat_messages', 'chat_messages_update_author_or_staff')
                ->for('update')->to($authenticated)
                ->usingAndCheck("chat.is_member(channel_id) and (user_id = {$uid} or {$staff})"),
        ];

        foreach (self::TABLES as $table) {
            $policies[] = Rls::policy($table, "{$table}_service_role")
                ->for('all')->to($service)->usingAndCheck('true');
        }

        return $policies;
    }

    private function createFunctions(): void
    {
        $authenticated = $this->role('authenticated');
        $service = $this->role('service');

        DB::unprepared(<<<SQL
            create schema if not exists chat;
            grant usage on schema chat to "{$authenticated}", "{$service}";

            create or replace function chat.is_member(channel uuid) returns boolean
            language sql stable security definer set search_path = public, pg_temp as \$\$
                select exists (
                    select 1 from chat_members m
                    where m.channel_id = channel and m.user_id = auth.uid()
                );
            \$\$;

            create or replace function chat.role_in(channel uuid) returns text
            language sql stable security definer set search_path = public, pg_temp as \$\$
                select m.role::text from chat_members m
                where m.channel_id = channel and m.user_id = auth.uid();
            \$\$;

            -- Names of accounts, and whether they may still be talked to.
            create or replace function chat.profiles(ids bigint[])
            returns table (id bigint, first_name text, last_name text, active boolean)
            language sql stable security definer set search_path = public, pg_temp as \$\$
                select u.id, u.first_name::text, u.last_name::text,
                    (u.email_verified_at is not null and not coalesce(u.is_blocked, false)
                        and (u.banned_until is null or u.banned_until <= now()))
                from users u
                where auth.uid() is not null and u.id = any(ids);
            \$\$;

            -- People picker: active accounts whose name contains the term.
            create or replace function chat.search_profiles(term text, max_rows integer)
            returns table (id bigint, first_name text, last_name text, active boolean)
            language sql stable security definer set search_path = public, pg_temp as \$\$
                select u.id, u.first_name::text, u.last_name::text, true
                from users u
                where auth.uid() is not null
                    and u.id <> auth.uid()
                    and u.email_verified_at is not null
                    and not coalesce(u.is_blocked, false)
                    and (u.banned_until is null or u.banned_until <= now())
                    and (coalesce(term, '') = ''
                        or strpos(lower(coalesce(u.first_name, '') || ' ' || coalesce(u.last_name, '')), lower(term)) > 0)
                order by u.first_name, u.last_name, u.id
                limit least(greatest(coalesce(max_rows, 20), 1), 50);
            \$\$;

            -- The direct conversation of the caller with `peer`, created once.
            create or replace function chat.open_direct(peer bigint) returns uuid
            language plpgsql security definer set search_path = public, pg_temp as \$\$
            declare
                me bigint := auth.uid();
                pair text;
                channel uuid;
            begin
                if me is null or peer is null or me = peer then
                    raise exception 'A direct conversation needs another account.' using errcode = '22023';
                end if;

                if not exists (select 1 from chat.profiles(array[peer]) p where p.active) then
                    raise exception 'This account cannot be reached.' using errcode = 'P0002';
                end if;

                pair := least(me, peer)::text || ':' || greatest(me, peer)::text;

                insert into chat_channels (id, type, created_by, direct_key, created_at, updated_at)
                values (gen_random_uuid(), 'direct', me, pair, now(), now())
                on conflict (direct_key) do nothing
                returning id into channel;

                if channel is null then
                    select c.id into channel from chat_channels c where c.direct_key = pair;
                else
                    insert into chat_members (channel_id, user_id, role, created_at, updated_at)
                    values (channel, me, 'member', now(), now()), (channel, peer, 'member', now(), now());
                end if;

                return channel;
            end;
            \$\$;

            revoke all on function chat.is_member(uuid), chat.role_in(uuid), chat.profiles(bigint[]),
                chat.search_profiles(text, integer), chat.open_direct(bigint) from public;
            grant execute on function chat.is_member(uuid), chat.role_in(uuid), chat.profiles(bigint[]),
                chat.search_profiles(text, integer), chat.open_direct(bigint) to "{$authenticated}", "{$service}";
            SQL);
    }

    private function createTriggers(): void
    {
        $authenticated = $this->role('authenticated');

        DB::unprepared(<<<SQL
            -- The creator of a channel is its first owner.
            create or replace function chat.channel_created() returns trigger
            language plpgsql security definer set search_path = public, pg_temp as \$\$
            begin
                if new.type <> 'direct' and new.created_by is not null then
                    insert into chat_members (channel_id, user_id, role, created_at, updated_at)
                    values (new.id, new.created_by, 'owner', now(), now())
                    on conflict (channel_id, user_id) do nothing;
                end if;
                return new;
            end;
            \$\$;

            -- A newcomer starts with everything read: the history of the
            -- channel is not "unread". The marker goes with the membership.
            create or replace function chat.member_changed() returns trigger
            language plpgsql security definer set search_path = public, pg_temp as \$\$
            begin
                if tg_op = 'DELETE' then
                    delete from chat_reads where channel_id = old.channel_id and user_id = old.user_id;
                    return null;
                end if;
                insert into chat_reads (channel_id, user_id, last_read_message_id, created_at, updated_at)
                values (new.channel_id, new.user_id,
                    (select m.id from chat_messages m where m.channel_id = new.channel_id order by m.id desc limit 1),
                    now(), now())
                on conflict (channel_id, user_id) do nothing;
                return null;
            end;
            \$\$;

            create or replace function chat.guard_channel() returns trigger
            language plpgsql set search_path = public, pg_temp as \$\$
            begin
                if current_user <> '{$authenticated}' then
                    return new;
                end if;
                if new.id <> old.id or new.created_by is distinct from old.created_by
                    or new.direct_key is distinct from old.direct_key
                    or (new.type <> old.type and 'direct' in (new.type, old.type)) then
                    raise exception 'This column of a channel cannot be changed.' using errcode = '42501';
                end if;
                return new;
            end;
            \$\$;

            create or replace function chat.guard_member() returns trigger
            language plpgsql set search_path = public, pg_temp as \$\$
            begin
                if current_user <> '{$authenticated}' then
                    return new;
                end if;
                if new.channel_id <> old.channel_id or new.user_id <> old.user_id then
                    raise exception 'A membership cannot be moved.' using errcode = '42501';
                end if;
                return new;
            end;
            \$\$;

            create or replace function chat.guard_message() returns trigger
            language plpgsql set search_path = public, pg_temp as \$\$
            declare
                parent record;
            begin
                if tg_op = 'INSERT' then
                    if new.parent_id is not null then
                        select m.channel_id, m.parent_id, m.deleted_at into parent
                        from chat_messages m where m.id = new.parent_id;
                        if not found or parent.channel_id <> new.channel_id
                            or parent.parent_id is not null or parent.deleted_at is not null then
                            raise exception 'A reply belongs to a message of the same channel.' using errcode = '23514';
                        end if;
                    end if;
                    if current_user = '{$authenticated}' then
                        new.reactions := '{}'::jsonb;
                        new.reply_count := 0;
                        new.last_reply_at := null;
                        new.edited_at := null;
                        new.pinned_at := null;
                        new.pinned_by := null;
                        new.deleted_at := null;
                    end if;
                    return new;
                end if;

                if current_user <> '{$authenticated}' then
                    return new;
                end if;
                if old.deleted_at is not null then
                    raise exception 'A deleted message cannot be changed.' using errcode = '42501';
                end if;
                -- Somebody else's message: pin it or delete it, never rewrite it.
                if old.user_id is distinct from auth.uid() and new.deleted_at is null and (
                    new.body is distinct from old.body or new.attachments <> old.attachments
                    or new.mentions <> old.mentions or new.edited_at is distinct from old.edited_at) then
                    raise exception 'Only its author edits a message.' using errcode = '42501';
                end if;
                if new.deleted_at is not null then
                    new.body := null;
                    new.attachments := '[]'::jsonb;
                    new.mentions := '[]'::jsonb;
                    new.pinned_at := null;
                    new.pinned_by := null;
                end if;
                return new;
            end;
            \$\$;

            -- Counters and ordering the members read, written by the database.
            create or replace function chat.message_written() returns trigger
            language plpgsql security definer set search_path = public, pg_temp as \$\$
            begin
                if tg_op = 'INSERT' then
                    update chat_channels set last_message_at = new.created_at where id = new.channel_id;
                    if new.parent_id is not null then
                        update chat_messages
                        set reply_count = reply_count + 1, last_reply_at = new.created_at
                        where id = new.parent_id;
                    end if;
                elsif new.parent_id is not null and old.deleted_at is null and new.deleted_at is not null then
                    update chat_messages set reply_count = greatest(reply_count - 1, 0) where id = new.parent_id;
                end if;
                return null;
            end;
            \$\$;

            create trigger chat_channels_created after insert on chat_channels
                for each row execute function chat.channel_created();
            create trigger chat_channels_guard before update on chat_channels
                for each row execute function chat.guard_channel();
            create trigger chat_members_changed after insert or delete on chat_members
                for each row execute function chat.member_changed();
            create trigger chat_members_guard before update on chat_members
                for each row execute function chat.guard_member();
            create trigger chat_messages_guard before insert or update on chat_messages
                for each row execute function chat.guard_message();
            create trigger chat_messages_written after insert or update of deleted_at on chat_messages
                for each row execute function chat.message_written();
            SQL);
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
