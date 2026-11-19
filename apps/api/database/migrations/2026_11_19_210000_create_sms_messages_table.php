<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio > SMS: the log of the text messages. The number is kept masked (for
 * display) and as a keyed hash (for lookups), never in clear; the body of a
 * sign-in code is never stored (`body` stays null), other bodies are cut to
 * 160 characters. `error` is scrubbed of numbers and secrets before it is
 * written. Purged after studio.sms.retention_days.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sms_messages')) {
            return;
        }

        Schema::create('sms_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider', 32);
            $table->string('recipient_masked', 32);
            $table->string('recipient_hash', 64);
            $table->string('purpose', 8);
            $table->string('status', 12);
            $table->string('provider_message_id', 128)->nullable();
            $table->text('body')->nullable();
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->index('created_at');
            $table->index(['status', 'created_at']);
            $table->index(['purpose', 'created_at']);
            $table->index(['recipient_hash', 'created_at']);
            $table->unique(['provider', 'provider_message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
    }
};
