<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A physical asset financed by a portfolio: a battery storage plant, a
     * datacenter, a solar farm...
     *
     * `type`, `status`, `capacity_unit` and `currency` are validated against
     * config/assets.php at the request layer rather than frozen in enum
     * columns. `capacity_unit` and `currency` are nullable on purpose: an empty
     * value means "inherit" (the type's default unit, the portfolio's
     * currency), which the model resolves through resolvedCapacityUnit() and
     * resolvedCurrency().
     */
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_id')->constrained('portfolios')->cascadeOnDelete();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('reference')->nullable()->unique();
            $table->string('type');
            $table->string('status')->default('planned');
            $table->string('operator')->nullable();
            $table->foreignId('country_id')->nullable()->constrained('countries')->nullOnDelete();
            $table->string('site')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('capacity_value', 15, 3)->nullable();
            $table->string('capacity_unit')->nullable();
            $table->date('commissioned_at')->nullable();
            $table->decimal('expected_annual_production', 18, 3)->nullable();
            $table->decimal('expected_annual_revenue', 18, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('portfolio_id');
            $table->index('type');
            $table->index('status');
            $table->index(['portfolio_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assets');
    }
};
