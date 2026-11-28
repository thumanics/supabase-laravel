<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The PKCE flows (GoTrue `auth.flow_state`): what a client proved it knows
 * (`code_challenge`) when it started a sign-in, then the single-use
 * authorization code it trades, with the verifier, for a session
 * (POST /auth/v1/token?grant_type=pkce). The code is kept by its hash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_flow_states', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Unknown until the identity provider answered (OAuth, SSO).
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('auth_code_hash', 64)->nullable()->unique();
            $table->string('code_challenge', 128);
            // s256 | plain
            $table->string('code_challenge_method', 8);
            // email, the OAuth provider, sso...
            $table->string('provider_type', 64);
            // magiclink | email/signup | recovery | invite | oauth | sso
            $table->string('authentication_method', 32);
            $table->timestamp('auth_code_issued_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['user_id', 'authentication_method']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_flow_states');
    }
};
