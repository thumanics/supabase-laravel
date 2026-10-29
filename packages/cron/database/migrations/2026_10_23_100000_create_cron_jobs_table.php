<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled jobs, the equivalent of pg_cron's `cron.job` table
 * (https://supabase.com/docs/guides/cron, `cron.schedule(name, schedule,
 * command)`): a name, a cron expression, what to run, and whether it is
 * active. pg_cron runs SQL; here `type` + `target` name an artisan command or
 * a job class from the allow lists of config/cron.php, with `arguments`.
 *
 * Row policies (administrators only): migration
 * add_rls_policies_to_cron_tables of the application.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cron_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('description', 255)->nullable();
            $table->string('schedule', 100);
            $table->string('timezone', 64)->nullable();
            $table->string('type', 16);
            $table->string('target', 255);
            $table->jsonb('arguments')->nullable();
            $table->boolean('active')->default(true)->index();
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status', 16)->nullable();
            $table->text('last_output')->nullable();
            $table->timestamp('next_run_at')->nullable()->index();
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cron_jobs');
    }
};
