<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The two metadata objects of a GoTrue user (same column names as
 * Supabase's auth.users):
 *   - raw_user_meta_data: what the person wrote (signUp `data`,
 *     updateUser `data`). Never read for an authorization.
 *   - raw_app_meta_data: what the server or an administrator wrote; no
 *     public endpoint writes it.
 * And, on a device session, how it was opened (the `amr` claim).
 */
return new class extends Migration
{
    private const COLUMNS = ['raw_user_meta_data', 'raw_app_meta_data'];

    public function up(): void
    {
        $table = (string) config('supabase-auth.users_table', 'users');

        if (Schema::hasTable($table)) {
            foreach (self::COLUMNS as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                        $blueprint->jsonb($column)->nullable();
                    });
                }
            }
        }

        if (Schema::hasTable('auth_sessions') && ! Schema::hasColumn('auth_sessions', 'auth_method')) {
            Schema::table('auth_sessions', function (Blueprint $blueprint): void {
                $blueprint->string('auth_method', 32)->nullable();
            });
        }
    }

    public function down(): void
    {
        $table = (string) config('supabase-auth.users_table', 'users');

        if (Schema::hasTable($table)) {
            foreach (self::COLUMNS as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                        $blueprint->dropColumn($column);
                    });
                }
            }
        }

        if (Schema::hasTable('auth_sessions') && Schema::hasColumn('auth_sessions', 'auth_method')) {
            Schema::table('auth_sessions', function (Blueprint $blueprint): void {
                $blueprint->dropColumn('auth_method');
            });
        }
    }
};
