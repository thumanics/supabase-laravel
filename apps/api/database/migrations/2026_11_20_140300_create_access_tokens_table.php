<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scoped personal access tokens (`sl_pat_…`) for a user's scripts and
 * integrations. Only the SHA-256 of the token is stored. Not granted to `anon`
 * / `authenticated` (deny by default): read and written by the service side.
 * Distinct from Sanctum's `personal_access_tokens`, which keeps working.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('access_tokens')) {
            return;
        }

        Schema::create('access_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('name', 120);
            $table->string('prefix', 16);
            $table->string('token_hash', 64)->unique();
            $table->json('scopes');
            $table->json('tables')->nullable();
            $table->json('buckets')->nullable();
            $table->json('ip_allowlist')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 64)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->timestamps();

            $table->index('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_tokens');
    }
};
