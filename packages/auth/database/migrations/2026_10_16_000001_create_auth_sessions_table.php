<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // browser (Laravel session cookie) | token (JWT + refresh token)
            $table->string('kind', 16)->default('browser');
            $table->string('aal', 8)->default('aal1');
            // Factor that elevated the session to aal2 (totp, email, recovery_code).
            $table->string('aal_factor', 32)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->string('device_name', 128)->nullable();
            // sha256 of the Laravel session id for browser sessions.
            $table->string('session_hash', 64)->nullable()->index();
            $table->unsignedInteger('idle_timeout_minutes')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('reauthenticated_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 64)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_sessions');
    }
};
