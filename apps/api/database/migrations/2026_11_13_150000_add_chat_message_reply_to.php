<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quoted reply: a message of the conversation may answer another message of
 * the same channel, shown above its text (not a thread: `parent_id` keeps
 * that meaning). Set when the message is written and never changed (the
 * column is not among the ones `authenticated` may update); the quoted
 * message being removed for good leaves the answer in place. Additive and
 * reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->uuid('reply_to_id')->nullable()->after('parent_id');
            $table->foreign('reply_to_id')->references('id')->on('chat_messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->dropForeign(['reply_to_id']);
            $table->dropColumn('reply_to_id');
        });
    }
};
