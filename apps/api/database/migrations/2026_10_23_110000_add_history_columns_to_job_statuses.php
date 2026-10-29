<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * job_statuses becomes the history of EVERY job (App\Listeners\RecordJobHistory,
 * on the queue events), not only of the Trackable ones:
 * - uuid: the queue job uuid (payload `uuid`), the key the listener upserts on;
 * - connection: queue connection (redis, sync...);
 * - duration_ms: processing time of the last attempt;
 * - error: exception class and message of the last failure;
 * - payload: summary of the queue payload (display name, tries, timeout,
 *   backoff, tags), never the serialized command.
 * `queue`, `attempts`, `status`, `started_at`, `finished_at`, `type` and
 * `user_id` already exist (imtigger/laravel-job-status).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_statuses', function (Blueprint $table): void {
            $table->string('uuid', 36)->nullable()->unique()->after('job_id');
            $table->string('connection', 64)->nullable()->after('queue');
            $table->unsignedInteger('duration_ms')->nullable()->after('finished_at');
            $table->text('error')->nullable()->after('output');
            $table->jsonb('payload')->nullable()->after('error');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('job_statuses', function (Blueprint $table): void {
            $table->dropIndex(['created_at']);
            $table->dropColumn(['uuid', 'connection', 'duration_ms', 'error', 'payload']);
        });
    }
};
