<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Soft deletion of an account (supabase-js `auth.admin.deleteUser(id, true)`,
 * GoTrue `auth.users.deleted_at`): the row stays, anonymised and closed for
 * good (AdminUserService). A column only, not Eloquent's SoftDeletes: the
 * user model keeps seeing every row, the package excludes the deleted ones
 * where it looks accounts up (Users).
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = (string) config('supabase-auth.users_table', 'users');

        if (! Schema::hasTable($table) || Schema::hasColumn($table, 'deleted_at')) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->timestamp('deleted_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        $table = (string) config('supabase-auth.users_table', 'users');

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'deleted_at')) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->dropColumn('deleted_at');
        });
    }
};
