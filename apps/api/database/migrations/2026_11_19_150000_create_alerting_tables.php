<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio > Alerts. `alert_rules` (a metric of a fixed catalogue, a comparator,
 * a threshold, a window and a "for" duration), `alert_channels` (the secrets
 * are one encrypted blob, never a clear column), `alert_states` (one row per
 * rule: ok / pending / firing and the counters of the hysteresis),
 * `alert_events` (history, purged after studio.alerts.retention_days) and
 * `alert_silences`. JSON columns are written by PHP (no JSON built in SQL:
 * the database may be SQL_ASCII).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('alert_channels')) {
            Schema::create('alert_channels', function (Blueprint $table): void {
                $table->id();
                $table->string('name')->unique();
                $table->string('type', 16);
                $table->boolean('enabled')->default(true);
                $table->text('settings');
                $table->text('secrets')->nullable();
                $table->timestamp('last_test_at')->nullable();
                $table->boolean('last_test_ok')->nullable();
                $table->text('last_error')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('alert_rules')) {
            Schema::create('alert_rules', function (Blueprint $table): void {
                $table->id();
                $table->string('name')->unique();
                $table->boolean('enabled')->default(true);
                $table->string('metric', 48);
                $table->string('comparator', 2);
                $table->double('threshold');
                $table->unsignedSmallInteger('window_minutes')->default(5);
                $table->unsignedSmallInteger('for_minutes')->default(0);
                $table->string('severity', 10)->default('warning');
                $table->text('channels');
                $table->unsignedInteger('repeat_minutes')->default(0);
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('alert_states')) {
            Schema::create('alert_states', function (Blueprint $table): void {
                $table->unsignedBigInteger('rule_id')->primary();
                $table->string('state', 10)->default('ok');
                $table->string('reading', 10)->default('value');
                $table->timestamp('since')->nullable();
                $table->unsignedInteger('breach_count')->default(0);
                $table->unsignedInteger('clear_count')->default(0);
                $table->double('last_value')->nullable();
                $table->timestamp('last_evaluated_at')->nullable();
                $table->timestamp('last_notified_at')->nullable();
                $table->timestamp('last_attempt_at')->nullable();
                $table->timestamps();

                $table->foreign('rule_id')->references('id')->on('alert_rules')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('alert_events')) {
            Schema::create('alert_events', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('rule_id')->nullable();
                $table->string('rule_name');
                $table->string('type', 16);
                $table->string('severity', 10);
                $table->string('metric', 48);
                $table->double('value')->nullable();
                $table->double('threshold')->nullable();
                $table->unsignedBigInteger('channel_id')->nullable();
                $table->string('channel_name')->nullable();
                $table->text('detail')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index('created_at');
                $table->index(['rule_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('alert_silences')) {
            Schema::create('alert_silences', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('rule_id')->nullable();
                $table->timestamp('until');
                $table->text('reason');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->foreign('rule_id')->references('id')->on('alert_rules')->cascadeOnDelete();
                $table->index('until');
            });
        }
    }

    public function down(): void
    {
        foreach (['alert_silences', 'alert_events', 'alert_states', 'alert_rules', 'alert_channels'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
