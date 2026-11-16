<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Enterprise single sign-on: the identity providers an administrator
 * registered (OpenID Connect or SAML 2.0), and the link between an account
 * and the subject a provider knows it by. Once that link exists the subject
 * identifies the account, not the e-mail the provider asserts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_sso_providers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // oidc | saml
            $table->string('type', 16);
            $table->string('name', 120);
            // E-mail domains (lower case) whose accounts sign in through this provider.
            $table->json('domains');
            $table->boolean('enabled')->default(true);
            // Protocol settings; the OIDC client secret is encrypted inside it.
            $table->json('config');
            $table->timestamps();

            $table->index('enabled');
        });

        Schema::create('auth_identities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained((string) config('supabase-auth.users_table', 'users'))->cascadeOnDelete();
            $table->foreignUuid('provider_id')->constrained('auth_sso_providers')->cascadeOnDelete();
            // `sub` of the ID token, or the SAML NameID.
            $table->string('subject', 255);
            $table->timestamp('last_sign_in_at')->nullable();
            $table->timestamps();

            $table->unique(['provider_id', 'subject']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_identities');
        Schema::dropIfExists('auth_sso_providers');
    }
};
