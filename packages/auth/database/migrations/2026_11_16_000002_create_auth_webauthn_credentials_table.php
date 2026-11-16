<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Passkeys (WebAuthn credentials) of the accounts: what the server keeps of
 * an authenticator, namely its public key and the last signature counter it
 * showed. Binary values are stored base64url encoded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_webauthn_credentials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained((string) config('supabase-auth.users_table', 'users'))->cascadeOnDelete();
            // At most 1023 bytes by the specification, 1364 characters once encoded.
            $table->string('credential_id', 1400)->unique();
            // COSE key, as the authenticator sent it.
            $table->text('public_key');
            // 0 for good when the authenticator does not count (synced passkeys).
            $table->unsignedBigInteger('sign_count')->default(0);
            $table->json('transports')->nullable();
            $table->uuid('aaguid')->nullable();
            // BE and BS flags: whether the key may be synced, and whether it is.
            // The first one never changes during the life of a credential.
            $table->boolean('backup_eligible')->nullable();
            $table->boolean('backed_up')->nullable();
            $table->string('friendly_name', 128)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_webauthn_credentials');
    }
};
