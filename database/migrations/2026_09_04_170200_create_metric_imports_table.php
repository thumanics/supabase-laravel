<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per ingestion attempt: the audit trail of how measurements got in.
     *
     * `asset_id` is nullable because a file carrying a `reference` column may
     * spread its rows over several assets of the same portfolio; the column
     * records the asset the upload was targeted at, not the only asset written.
     */
    public function up(): void
    {
        Schema::create('metric_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->nullable()->constrained('assets')->cascadeOnDelete();
            $table->string('filename');
            $table->string('stored_path')->nullable();
            $table->string('source')->default('csv_import');
            $table->string('status')->default('pending')->index();
            $table->unsignedInteger('rows_total')->default(0);
            $table->unsignedInteger('rows_imported')->default(0);
            $table->unsignedInteger('rows_updated')->default(0);
            $table->unsignedInteger('rows_rejected')->default(0);
            $table->json('errors')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['asset_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('metric_imports');
    }
};
