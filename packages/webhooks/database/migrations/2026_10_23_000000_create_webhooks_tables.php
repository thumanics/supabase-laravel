<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Database webhooks (https://supabase.com/docs/guides/database/webhooks):
 *  - webhooks: one row per hook = a published table + the events it fires
 *    on + the URL + the HMAC secret (encrypted at rest, Eloquent cast);
 *  - webhook_deliveries: one row per HTTP attempt (status, HTTP code,
 *    duration, error), the rows of one change sharing `event_id`.
 *
 * Neither table is granted to anon / authenticated here: the next migration
 * (add_rls_policies_to_webhook_tables) opens them to the admin roles only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table('webhooks'), function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('table_name', 63);
            $table->jsonb('events');
            $table->text('url');
            $table->text('secret');
            $table->boolean('enabled')->default(true);
            $table->jsonb('headers')->nullable();
            $table->unsignedSmallInteger('timeout_seconds')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['table_name', 'enabled']);
        });

        Schema::create($this->table('deliveries'), function (Blueprint $table): void {
            $table->id();
            $table->foreignId('webhook_id')->constrained($this->table('webhooks'))->cascadeOnDelete();
            $table->uuid('event_id');
            $table->unsignedBigInteger('outbox_id')->nullable();
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->boolean('manual')->default(false);
            $table->string('event_type', 6);
            $table->string('table_name', 63);
            $table->jsonb('payload');
            $table->string('status', 10);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->text('response_body')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestampTz('scheduled_at');
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('created_at');

            $table->index(['webhook_id', 'id']);
            $table->index(['event_id']);
            $table->index(['status', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table('deliveries'));
        Schema::dropIfExists($this->table('webhooks'));
    }

    private function table(string $key): string
    {
        return (string) config("webhooks.tables.{$key}", $key === 'webhooks' ? 'webhooks' : 'webhook_deliveries');
    }
};
