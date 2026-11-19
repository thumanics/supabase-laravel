<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The identifier a device chose for a message it wrote without a network, kept
 * only to recognise a replay (the answer was lost, the same message is sent
 * again). The primary key stays the server's own: it orders the history and the
 * read markers, so a client must never pick it. Set when the message is written
 * and never changed (the column is not among the ones `authenticated` may
 * update). Unique per author. Additive and reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->uuid('client_id')->nullable()->after('user_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('create unique index chat_messages_user_client_unique on chat_messages (user_id, client_id) where client_id is not null');
        } else {
            Schema::table('chat_messages', function (Blueprint $table): void {
                $table->unique(['user_id', 'client_id'], 'chat_messages_user_client_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->dropIndex('chat_messages_user_client_unique');
            $table->dropColumn('client_id');
        });
    }
};
