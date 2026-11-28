<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The secret of the e-mail verification link gets a column of its own.
 *
 * It was `users.uuid`, replaced each time a link was used or the address
 * changed. But the uuid is the identity of the account (the `sub` of its
 * tokens with AUTH_JWT_SUBJECT=uuid, hence the owner of its rows under Row
 * Level Security): rotating it changed who the account was. The link now
 * binds the id, this nonce and the sha1 of the address; the nonce rotates,
 * the uuid stays.
 *
 * Nullable, no backfill: an account gets its nonce with its next link
 * (GenerateLinkController::emailVerificationUrl). The links e-mailed before
 * this migration carry the uuid and no longer verify: the account asks for
 * a new one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'email_verification_nonce')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('email_verification_nonce', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'email_verification_nonce')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('email_verification_nonce');
            });
        }
    }
};
