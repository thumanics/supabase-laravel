<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The second factor is validated per credential: a Sanctum token of an
 * OTP-enabled account is refused (EnsureOtpIsVerified) until a code has been
 * verified with THAT token. See App\Services\SecondFactorSession.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('personal_access_tokens', 'otp_verified_at')) {
            Schema::table('personal_access_tokens', function (Blueprint $table) {
                $table->timestamp('otp_verified_at')->nullable()->after('abilities');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('personal_access_tokens', 'otp_verified_at')) {
            Schema::table('personal_access_tokens', function (Blueprint $table) {
                $table->dropColumn('otp_verified_at');
            });
        }
    }
};
