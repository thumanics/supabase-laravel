<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a personal access token was revoked when the platform did it (password
 * change, sessions revoked by an administrator, blocked account...).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('access_tokens') || Schema::hasColumn('access_tokens', 'revoked_reason')) {
            return;
        }

        Schema::table('access_tokens', function (Blueprint $table): void {
            $table->string('revoked_reason', 64)->nullable()->after('revoked_by');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('access_tokens', 'revoked_reason')) {
            Schema::table('access_tokens', function (Blueprint $table): void {
                $table->dropColumn('revoked_reason');
            });
        }
    }
};
