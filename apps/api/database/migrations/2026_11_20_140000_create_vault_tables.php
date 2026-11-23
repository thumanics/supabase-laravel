<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Secrets vault: the secrets (value encrypted with a per-secret data key, the
 * data key wrapped by the master key), their previous versions and the access
 * log. No grant to `anon` / `authenticated` (deny by default), no policy: only
 * the service side reads these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vault_secrets')) {
            Schema::create('vault_secrets', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name', 160)->unique();
                $table->text('description')->nullable();
                $table->text('ciphertext');
                $table->text('wrapped_key');
                $table->string('key_id', 16);
                $table->unsignedInteger('version')->default(1);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->timestamp('last_accessed_at')->nullable();
            });
        }

        if (! Schema::hasTable('vault_secret_versions')) {
            Schema::create('vault_secret_versions', function (Blueprint $table): void {
                $table->id();
                $table->uuid('secret_id');
                $table->unsignedInteger('version');
                $table->text('ciphertext');
                $table->text('wrapped_key');
                $table->string('key_id', 16);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->unique(['secret_id', 'version']);
                $table->foreign('secret_id')->references('id')->on('vault_secrets')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('vault_access_log')) {
            Schema::create('vault_access_log', function (Blueprint $table): void {
                $table->id();
                $table->uuid('secret_id')->nullable()->index();
                $table->string('secret_name', 160);
                $table->string('actor_type', 16);
                $table->string('actor', 120);
                $table->string('action', 16);
                $table->string('ip', 64)->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vault_access_log');
        Schema::dropIfExists('vault_secret_versions');
        Schema::dropIfExists('vault_secrets');
    }
};
