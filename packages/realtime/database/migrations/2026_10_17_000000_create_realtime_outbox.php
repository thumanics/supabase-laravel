<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Realtime\Schema\PublicationSchema;

/**
 * Transactional outbox of the realtime package:
 *  - realtime_outbox: one row per change of a published table, written by the
 *    AFTER trigger in the writer's transaction (gone with a rollback), read
 *    and marked by `php artisan realtime:listen`;
 *  - realtime_subscriptions: who joined which table channel, so the listener
 *    knows whose RLS visibility to check (Supabase: realtime.subscription);
 *  - schema `realtime` + function realtime.capture_changes() (SECURITY
 *    DEFINER), then the triggers of the tables declared in
 *    config('realtime.publications') that already exist.
 *
 * Neither table is granted to anon / authenticated: the deny-by-default
 * privileges of the rls package keep the outbox (which holds full rows)
 * out of reach of SQL run under a user's role; service_role gets ALL through
 * the default privileges.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        $schema = app(PublicationSchema::class);

        Schema::create($schema->outboxTable(), function (Blueprint $table): void {
            $table->id();
            $table->string('table_schema', 63);
            $table->string('table_name', 63);
            $table->string('operation', 6);
            $table->jsonb('row_key');
            $table->jsonb('record')->nullable();
            $table->jsonb('old_record')->nullable();
            $table->timestampTz('created_at');
            $table->timestampTz('published_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();

            $table->index(['published_at']);
        });

        Schema::create($this->subscriptionsTable(), function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('table_name', 63);
            $table->string('socket_id', 64);
            $table->timestampTz('created_at');

            $table->unique(['socket_id', 'table_name']);
            $table->index(['table_name', 'created_at']);
            $table->index(['user_id']);
        });

        $schema->sync();
    }

    public function down(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        $schema = app(PublicationSchema::class);

        foreach (array_keys($schema->published()) as $table) {
            $schema->unpublish($table);
        }

        $schema->dropFunctions();

        Schema::dropIfExists($this->subscriptionsTable());
        Schema::dropIfExists($schema->outboxTable());

        try {
            Schema::getConnection()->unprepared('drop schema if exists '.PublicationSchema::SCHEMA);
        } catch (Throwable) {
            // Something else lives in the schema: keep it.
        }
    }

    private function subscriptionsTable(): string
    {
        return (string) config('realtime.subscriptions.table', 'realtime_subscriptions');
    }

    private function isPostgres(): bool
    {
        return Schema::getConnection()->getDriverName() === 'pgsql';
    }
};
