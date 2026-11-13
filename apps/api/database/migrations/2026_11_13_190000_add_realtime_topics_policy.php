<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Private topics of the Supabase Realtime (Phoenix) server, for everything
 * the application broadcasts (BROADCAST_CONNECTION=phoenix): an account may
 * read a topic, and write to it (presence, client events), when the token
 * the API signed for it lists that topic (claim `topics`, see
 * App\Http\Controllers\PhoenixAuthController). The decision stays in the
 * channel callbacks of the application; the database only checks the list.
 *
 * Nothing is done where the server never ran (no realtime.messages table).
 */
return new class extends Migration
{
    private const POLICIES = ['realtime_topics_granted_read' => 'select', 'realtime_topics_granted_write' => 'insert'];

    public function up(): void
    {
        if (! $this->ready()) {
            return;
        }

        $granted = "coalesce(auth.jwt() -> 'topics', '[]'::jsonb) ? realtime.topic()";

        foreach (self::POLICIES as $name => $command) {
            DB::unprepared("drop policy if exists {$name} on realtime.messages");
            DB::unprepared($command === 'select'
                ? "create policy {$name} on realtime.messages for select to authenticated using ({$granted})"
                : "create policy {$name} on realtime.messages for insert to authenticated with check ({$granted})");
        }
    }

    public function down(): void
    {
        if ($this->ready()) {
            foreach (array_keys(self::POLICIES) as $name) {
                DB::unprepared("drop policy if exists {$name} on realtime.messages");
            }
        }
    }

    private function ready(): bool
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return false;
        }

        $row = DB::selectOne(<<<'SQL'
            select to_regclass('realtime.messages') is not null
               and to_regprocedure('realtime.topic()') is not null
               and to_regprocedure('auth.jwt()') is not null as ready
            SQL);

        return $row !== null && (bool) $row->ready;
    }
};
