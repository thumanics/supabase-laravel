<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the account proved it holds the phone number of its profile (a code
 * sent by text message). Sign-in by text message only accepts a verified
 * number. The application clears it when the number changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = (string) config('supabase-auth.users_table', 'users');

        if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'phone_verified_at')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->timestamp('phone_verified_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        $table = (string) config('supabase-auth.users_table', 'users');

        if (Schema::hasTable($table) && Schema::hasColumn($table, 'phone_verified_at')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('phone_verified_at');
            });
        }
    }
};
