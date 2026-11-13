<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Realtime\Facades\Realtime;

/**
 * Publishes the chat tables to the realtime outbox (packages/realtime):
 * the capture triggers are installed here because the tables are created
 * after the migration of the package. Visibility and events are declared
 * in config/realtime.php (`publications`), which `realtime:sync` re-applies.
 *
 * - chat_messages (insert, update): a new message, an edit, a deletion
 *   (soft: an update), a reaction, a pin, a reply count. Each change is
 *   re-read under the claims of every subscriber: only the members of the
 *   channel receive it.
 * - chat_members (insert, update, delete): somebody joined, left or
 *   changed role, including the subscriber itself being invited.
 *
 * chat_channels and chat_reads are not published: the first changes with
 * every message (last_message_at), the second is private to its account.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const PUBLISHED = [
        'chat_messages' => ['insert', 'update'],
        'chat_members' => ['insert', 'update', 'delete'],
    ];

    public function up(): void
    {
        if (! $this->canPublish()) {
            return;
        }

        foreach (self::PUBLISHED as $table => $events) {
            Realtime::publish($table, $events);
        }
    }

    public function down(): void
    {
        if (! $this->canPublish()) {
            return;
        }

        foreach (array_keys(self::PUBLISHED) as $table) {
            Realtime::unpublish($table);
        }
    }

    private function canPublish(): bool
    {
        return Schema::getConnection()->getDriverName() === 'pgsql'
            && Schema::hasTable('realtime_outbox')
            && Schema::hasTable('chat_messages');
    }
};
