<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drop the `dynamic_routes` table.
     *
     * The feature it backed (Backoffice\DynamicRouteController) wrote PHP
     * controller and model files to disk from request input, i.e. remote code
     * execution for anyone who reached the backoffice (security audit,
     * VULN-022). It is superseded by the runtime `modules` feature, which
     * stores definitions as data and never touches the filesystem.
     *
     * The original create-table migration is intentionally left untouched so
     * the migration history stays replayable.
     */
    public function up(): void
    {
        Schema::dropIfExists('dynamic_routes');
    }

    /**
     * Recreate the table shell only. The controller, model and service
     * provider are gone for good, so nothing reads it any more.
     */
    public function down(): void
    {
        if (Schema::hasTable('dynamic_routes')) {
            return;
        }

        Schema::create('dynamic_routes', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('uri');
            $table->string('method')->default('GET');
            $table->string('controller')->nullable();
            $table->string('action')->nullable();
            $table->text('description')->nullable();
            $table->boolean('requires_auth')->default(true);
            $table->string('guard')->default('web');
            $table->json('middleware')->nullable();
            $table->json('permissions')->nullable();
            $table->json('roles')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('order')->default(0);
            $table->json('meta')->nullable();
            $table->timestamps();
        });
    }
};
