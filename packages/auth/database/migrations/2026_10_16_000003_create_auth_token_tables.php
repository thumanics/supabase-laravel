<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_signing_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // standby | current | previous | retired
            $table->string('status', 16)->index();
            $table->string('algorithm', 8)->default('ES256');
            // Private key PEM, encrypted with the application key.
            $table->text('private_key');
            // Public JWK (x, y, crv, kty).
            $table->json('public_jwk');
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
        });

        Schema::create('auth_refresh_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('session_id')->constrained('auth_sessions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->foreignUuid('parent_id')->nullable();
            // Encrypted plain value of the token that replaced this one,
            // returned again when the rotation is retried inside the grace
            // window (Supabase reuse interval).
            $table->text('successor')->nullable();
            $table->boolean('revoked')->default(false);
            $table->timestamp('used_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['session_id', 'revoked']);
        });

        Schema::create('auth_one_time_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // magiclink | recovery | reauthentication
            $table->string('type', 32);
            $table->string('token_hash', 64)->unique();
            $table->string('relates_to', 255)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_one_time_tokens');
        Schema::dropIfExists('auth_refresh_tokens');
        Schema::dropIfExists('auth_signing_keys');
    }
};
