<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connection `platform`: the failed re-authentications of a console session
 * are counted on the session, never on the account (whose counter anybody can
 * raise by failing to sign in). Run by `platform:install`.
 */
return new class extends Migration
{
    protected $connection = 'platform';

    public function up(): void
    {
        Schema::connection('platform')->table('platform_sessions', function (Blueprint $table): void {
            $table->unsignedInteger('failed_attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->table('platform_sessions', function (Blueprint $table): void {
            $table->dropColumn('failed_attempts');
        });
    }
};
