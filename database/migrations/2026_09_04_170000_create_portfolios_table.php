<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A portfolio groups the physical assets a fund finances.
     *
     * `currency` is the reporting currency every asset of the portfolio falls
     * back to; the allowed values live in config/assets.php, never in an enum
     * column, so adding one is a config change rather than a migration.
     */
    public function up(): void
    {
        Schema::create('portfolios', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('manager')->nullable();
            $table->string('currency', 3)->default('XOF');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portfolios');
    }
};
