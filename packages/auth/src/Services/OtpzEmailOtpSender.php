<?php

namespace SupabaseLaravel\Auth\Services;

use App\Http\Controllers\Actions\SendUserOtp;
use BenBjurstrom\Otpz\Actions\SendOtp;
use BenBjurstrom\Otpz\Enums\OtpStatus;
use BenBjurstrom\Otpz\Models\Otp;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Hash;
use SupabaseLaravel\Auth\Contracts\EmailOtpSender;

/**
 * E-mail codes through benbjurstrom/otpz. The code is sent by the class
 * named in `supabase-auth.mfa.email.sender` (handle(string $email): Otp),
 * the application's own sender when it has one, otherwise otpz's SendOtp.
 */
class OtpzEmailOtpSender implements EmailOtpSender
{
    public function send(Authenticatable $user): string
    {
        $sender = config('supabase-auth.mfa.email.sender');

        if (! is_string($sender) || ! class_exists($sender)) {
            $sender = class_exists(SendUserOtp::class)
                ? SendUserOtp::class
                : SendOtp::class;
        }

        $otp = app($sender)->handle((string) $user->email);

        return (string) $otp->getKey();
    }

    public function verify(Authenticatable $user, string $otpId, string $code): bool
    {
        /** @var Otp|null $otp */
        $otp = Otp::query()
            ->whereKey($otpId)
            ->where('user_id', $user->getAuthIdentifier())
            ->first();

        if ($otp === null || $otp->status !== OtpStatus::ACTIVE) {
            return false;
        }

        if ($otp->created_at->copy()->addMinutes((int) config('otpz.expiration', 5))->isPast()) {
            $otp->forceFill(['status' => OtpStatus::EXPIRED])->save();

            return false;
        }

        if (! Hash::check($code, $otp->code)) {
            $otp->increment('attempts');

            return false;
        }

        $otp->forceFill(['status' => OtpStatus::USED])->save();

        return true;
    }
}
