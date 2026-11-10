<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auth settings an administrator changes from the studio without a
 * deployment, the equivalent of the "General configuration" page of the
 * Supabase dashboard (https://supabase.com/docs/guides/auth/general-configuration:
 * allow new users to sign up, password requirements, session / token
 * lifetimes, enabled providers). One row per key, the value as JSON; a key
 * without a row keeps the default of config/supabase-auth.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_settings', function (Blueprint $table): void {
            $table->string('key', 64)->primary();
            $table->jsonb('value')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_settings');
    }
};
