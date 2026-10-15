<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_mfa_factors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // totp | email | webauthn
            $table->string('type', 16);
            // unverified | verified
            $table->string('status', 16)->default('unverified');
            $table->string('friendly_name', 128)->nullable();
            // Encrypted TOTP secret (null for the e-mail factor).
            $table->text('secret')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'type', 'status']);
        });

        Schema::create('auth_mfa_challenges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('factor_id')->constrained('auth_mfa_factors')->cascadeOnDelete();
            $table->string('ip', 45)->nullable();
            // For the e-mail factor: id of the otpz code sent.
            $table->string('otp_id', 64)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::create('auth_recovery_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('code_hash', 255);
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_recovery_codes');
        Schema::dropIfExists('auth_mfa_challenges');
        Schema::dropIfExists('auth_mfa_factors');
    }
};
