<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Realtime\Schema\BroadcastSchema;

/**
 * Broadcast from the Database and Broadcast Replay:
 *  - realtime_broadcasts: one row per message sent with realtime.send()
 *    (from a trigger, a function, SQL), written in the sender's
 *    transaction, relayed by `php artisan realtime:listen` and kept for
 *    the replay until `realtime.broadcast.retention_days`;
 *  - functions realtime.send() and realtime.broadcast_changes()
 *    (BroadcastSchema: SECURITY DEFINER, EXECUTE revoked from PUBLIC).
 *
 * Like the outbox, the table is never granted to anon / authenticated:
 * a message is only read through the replay endpoint, after the rule of
 * its channel.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        $schema = app(BroadcastSchema::class);

        if (! Schema::hasTable($schema->table())) {
            Schema::create($schema->table(), function (Blueprint $table): void {
                $table->id();
                $table->text('topic');
                $table->text('event');
                $table->jsonb('payload');
                $table->boolean('private')->default(true);
                $table->timestampTz('created_at');
                $table->timestampTz('published_at')->nullable();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->text('last_error')->nullable();

                $table->index(['topic', 'published_at']);
                $table->index(['published_at']);
                $table->index(['created_at']);
            });
        }

        if (! $schema->install()) {
            // The functions exist and belong to another role (the Supabase
            // Realtime server ran as someone else): run `php artisan
            // realtime:sync` as their owner, or drop them, to install these.
            logger()->warning('realtime: realtime.send() belongs to another role and was left as it is; broadcasts from the database will not be relayed by the application.');
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        $schema = app(BroadcastSchema::class);
        $schema->drop();

        Schema::dropIfExists($schema->table());
    }
};
