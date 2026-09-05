<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per investor report: a portfolio, a period, and the figures that
     * were true when it was generated.
     *
     * `summary` holds the computed figures rather than a reference to them. A
     * report handed to an investor must keep saying what it said the day it was
     * signed, even after an operator corrects a measurement six weeks later —
     * so the row is a snapshot, never a live query.
     *
     * The UNIQUE (portfolio_id, period_start, period_end) is what keeps the
     * archive readable: regenerating a period replaces its row instead of
     * piling up a dozen near-identical PDFs the fund then has to choose between.
     */
    public function up(): void
    {
        Schema::create('portfolio_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_id')->constrained('portfolios')->cascadeOnDelete();
            $table->string('title');
            $table->string('period');
            $table->date('period_start');
            $table->date('period_end');
            $table->string('status')->default('pending')->index();
            $table->json('summary')->nullable();
            $table->string('file_path')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('filename')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['portfolio_id', 'period_start']);
            $table->unique(['portfolio_id', 'period_start', 'period_end'], 'portfolio_reports_period_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portfolio_reports');
    }
};
