<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Temporary bans (Supabase `ban_duration`, auth.users.banned_until) and
 * invitations (auth.admin.inviteUserByEmail: invited_by / invited_at) on the
 * users table of the application. The RLS grants of the application
 * whitelist the profile columns `authenticated` may update, so these columns
 * stay administrative by construction.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = (string) config('supabase-auth.users_table', 'users');

        Schema::table($table, function (Blueprint $blueprint) use ($table) {
            if (! Schema::hasColumn($table, 'banned_until')) {
                $blueprint->timestamp('banned_until')->nullable()->index();
            }
            if (! Schema::hasColumn($table, 'invited_by')) {
                $blueprint->unsignedBigInteger('invited_by')->nullable()->index();
            }
            if (! Schema::hasColumn($table, 'invited_at')) {
                $blueprint->timestamp('invited_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        $table = (string) config('supabase-auth.users_table', 'users');

        Schema::table($table, function (Blueprint $blueprint) use ($table) {
            foreach (['banned_until', 'invited_by', 'invited_at'] as $column) {
                if (Schema::hasColumn($table, $column)) {
                    $blueprint->dropColumn($column);
                }
            }
        });
    }
};
