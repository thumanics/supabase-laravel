<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who may join the room of a chat channel on the Supabase Realtime (Phoenix)
 * server. That server authorizes a private room by reading realtime.messages
 * under the role and the claims of the token: this policy lets a signed-in
 * account read the topic `chat:{channel id}` only when it is a member of
 * that channel (same chat.is_member() as the policies of the chat tables).
 *
 * Nothing is done where the server never ran (no realtime.messages table:
 * tests, an installation without it); run `php artisan migrate` again after
 * its first start if this migration came first.
 */
return new class extends Migration
{
    private const POLICY = 'chat_rooms_members_read';

    public function up(): void
    {
        if (! $this->ready()) {
            return;
        }

        DB::unprepared('drop policy if exists '.self::POLICY.' on realtime.messages');
        DB::unprepared(<<<'SQL'
            create policy chat_rooms_members_read on realtime.messages
            for select to authenticated
            using (
                realtime.topic() ~ '^chat:[0-9a-fA-F-]{36}$'
                and chat.is_member(substring(realtime.topic() from 6)::uuid)
            )
            SQL);
    }

    public function down(): void
    {
        if ($this->ready()) {
            DB::unprepared('drop policy if exists '.self::POLICY.' on realtime.messages');
        }
    }

    private function ready(): bool
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return false;
        }

        $row = DB::selectOne("select to_regclass('realtime.messages') is not null and to_regprocedure('realtime.topic()') is not null as ready");

        return $row !== null && (bool) $row->ready;
    }
};
