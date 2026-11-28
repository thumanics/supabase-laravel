<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anonymous users (supabase-js `signInAnonymously`, GoTrue
 * `auth.users.is_anonymous`): an account without an address until the
 * person links one (PUT /auth/v1/user then the e-mailed link). The address
 * becomes optional; the unique index still holds for the others (PostgreSQL
 * never compares two NULLs as equal).
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = (string) config('supabase-auth.users_table', 'users');

        if (! Schema::hasTable($table)) {
            return;
        }

        if (! Schema::hasColumn($table, 'is_anonymous')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->boolean('is_anonymous')->default(false)->index();
            });
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        $table = (string) config('supabase-auth.users_table', 'users');

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'is_anonymous')) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->dropColumn('is_anonymous');
        });
    }
};
