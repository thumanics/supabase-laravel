<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The measurement series.
     *
     * The UNIQUE (asset_id, metric, measured_on) is the property the whole
     * ingestion pipeline rests on: re-importing the same day updates the row
     * instead of duplicating it, which is what makes an import idempotent.
     */
    public function up(): void
    {
        Schema::create('asset_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->string('metric');
            $table->date('measured_on');
            $table->decimal('value', 20, 4);
            $table->string('unit')->nullable();
            $table->string('source')->default('manual');
            $table->foreignId('metric_import_id')->nullable()->constrained('metric_imports')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Also serves as the (asset_id) and (asset_id, metric) index: the
            // series lookups all start from the asset, which is the leftmost
            // column of this key.
            $table->unique(['asset_id', 'metric', 'measured_on'], 'asset_metrics_unique_point');
            $table->index('metric');
            $table->index('measured_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_metrics');
    }
};
