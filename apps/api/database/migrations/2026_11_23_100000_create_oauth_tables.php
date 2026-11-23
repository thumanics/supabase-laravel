<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Minimal OAuth 2.1 authorization server (authorization code + PKCE, rotating
 * refresh tokens). OAuth access tokens are rows of `access_tokens` (`kind` =
 * 'oauth', `oauth_client_id`), so scopes, restrictions and revocations are the
 * ones of the personal access tokens. Only SHA-256 hashes of codes, refresh
 * tokens and client secrets are stored. Not granted to `anon` / `authenticated`
 * (deny by default): read and written by the service side only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('oauth_clients')) {
            Schema::create('oauth_clients', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name', 120);
                $table->json('redirect_uris');
                $table->string('type', 12);
                $table->string('secret_hash', 64)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->json('allowed_scopes');
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();

                $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('oauth_auth_codes')) {
            Schema::create('oauth_auth_codes', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('code_hash', 64)->unique();
                $table->uuid('client_id');
                $table->unsignedBigInteger('user_id');
                $table->json('scopes');
                $table->text('redirect_uri');
                $table->string('code_challenge', 128);
                $table->timestamp('expires_at');
                $table->timestamp('used_at')->nullable();
                $table->uuid('access_token_id')->nullable();
                $table->timestamps();

                $table->index('user_id');
                $table->foreign('client_id')->references('id')->on('oauth_clients')->cascadeOnDelete();
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('oauth_refresh_tokens')) {
            Schema::create('oauth_refresh_tokens', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('token_hash', 64)->unique();
                $table->uuid('client_id');
                $table->unsignedBigInteger('user_id');
                $table->json('scopes');
                $table->uuid('family_id');
                $table->uuid('access_token_id')->nullable();
                $table->timestamp('expires_at');
                $table->timestamp('revoked_at')->nullable();
                $table->uuid('replaced_by')->nullable();
                $table->timestamps();

                $table->index('family_id');
                $table->index(['user_id', 'client_id']);
                $table->foreign('client_id')->references('id')->on('oauth_clients')->cascadeOnDelete();
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }

        if (Schema::hasTable('access_tokens') && ! Schema::hasColumn('access_tokens', 'kind')) {
            Schema::table('access_tokens', function (Blueprint $table): void {
                $table->string('kind', 12)->default('personal');
                $table->uuid('oauth_client_id')->nullable();

                $table->index('oauth_client_id');
                $table->foreign('oauth_client_id')->references('id')->on('oauth_clients')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('access_tokens', 'kind')) {
            Schema::table('access_tokens', function (Blueprint $table): void {
                $table->dropForeign(['oauth_client_id']);
                $table->dropIndex(['oauth_client_id']);
                $table->dropColumn(['kind', 'oauth_client_id']);
            });
        }

        Schema::dropIfExists('oauth_refresh_tokens');
        Schema::dropIfExists('oauth_auth_codes');
        Schema::dropIfExists('oauth_clients');
    }
};
