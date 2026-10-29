<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per execution of a scheduled job, the equivalent of pg_cron's
 * `cron.job_run_details` (https://supabase.com/docs/guides/cron: status,
 * return_message, start_time, end_time). Pruned by `cron:prune`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cron_job_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cron_job_id')->constrained('cron_jobs')->cascadeOnDelete();
            $table->string('status', 16)->index();
            $table->string('trigger', 16)->default('schedule');
            $table->timestamp('started_at')->index();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->integer('exit_code')->nullable();
            $table->text('output')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cron_job_runs');
    }
};
