<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio > Log drains. `log_drains` holds the destinations an administrator
 * configures (the secrets are one encrypted blob, never a clear column);
 * `log_drain_events` is the buffer the log handler appends to and the
 * scheduled command `logs:drain` ships from, one cursor (`cursor_id`) per
 * drain. Texts are JSON written by PHP (no JSON built in SQL: the database
 * may be SQL_ASCII).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('log_drains')) {
            Schema::create('log_drains', function (Blueprint $table): void {
                $table->id();
                $table->string('name')->unique();
                $table->string('type', 16);
                $table->boolean('enabled')->default(true);
                $table->text('sources');
                $table->string('min_level', 16)->default('info');
                $table->text('settings');
                $table->text('secrets')->nullable();
                $table->unsignedBigInteger('cursor_id')->default(0);
                $table->timestamp('last_attempt_at')->nullable();
                $table->timestamp('last_success_at')->nullable();
                $table->timestamp('next_attempt_at')->nullable();
                $table->text('last_error')->nullable();
                $table->unsignedInteger('consecutive_failures')->default(0);
                $table->unsignedBigInteger('delivered_total')->default(0);
                $table->unsignedBigInteger('dropped_total')->default(0);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('log_drain_events')) {
            Schema::create('log_drain_events', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->string('source', 16);
                $table->unsignedSmallInteger('level');
                $table->text('message');
                $table->text('context');
                $table->timestamp('logged_at', 6);
                // Written by the database: the delivery only ships what has settled.
                $table->timestamp('created_at', 6)->useCurrent();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('log_drain_events');
        Schema::dropIfExists('log_drains');
    }
};
