<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Services\AuditLogger;
use SupabaseLaravel\Auth\Services\PhoneOtpService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Services\TokenService;
use SupabaseLaravel\Auth\Support\AccountBan;
use Throwable;

/**
 * Sign-in by text message (Supabase: signInWithOtp({ phone }) / verifyOtp).
 *
 * - POST /auth/v1/otp {phone}                 sends a code to a known, verified number
 * - POST /auth/v1/otp/verify {phone, token}   opens the session
 * - POST /auth/v1/phone/challenge             (signed in) sends a code to the number of the profile
 * - POST /auth/v1/phone/verify {token}        (signed in) marks that number as verified
 *
 * The answer of the first route is the same whether the number is known or
 * not. Off unless config supabase-auth.sms.enabled.
 */
class PhoneOtpController extends Controller
{
    public function __construct(
        private readonly AuthFactory $auth,
        private readonly PhoneOtpService $otp,
        private readonly SessionManager $sessions,
        private readonly TokenService $tokens,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $log,
    ) {}

    public function send(Request $request): JsonResponse
    {
        if (! $this->otp->enabled()) {
            return $this->error('Sign-in by text message is disabled.', 'disabled', 404);
        }

        $phone = $this->otp->normalize((string) $request->validate(['phone' => ['required', 'string', 'max:32']])['phone']);
        $user = $phone === null ? null : $this->otp->accountFor($phone);

        if ($phone !== null && $user !== null && empty($user->is_blocked) && ! AccountBan::isBanned($user)) {
            // Sent once the answer has left: calling the provider takes time,
            // and an answer slower for a known number would tell which
            // numbers have an account.
            $sent = false;

            app()->terminating(function () use ($phone, $user, $request, &$sent): void {
                // A terminating callback stays registered where the application
                // outlives the request (tests, a long-running server).
                if ($sent) {
                    return;
                }
                $sent = true;

                try {
                    $this->otp->send($phone, PhoneOtpService::SIGN_IN, $user);
                    $this->audit->log(AuditLogger::SMS_OTP_SENT, $user, null, ['purpose' => PhoneOtpService::SIGN_IN], $request);
                } catch (Throwable $exception) {
                    // Same answer as for an unknown number; the failure is ours to see.
                    $this->log->error('supabase-auth: SMS could not be sent', ['error' => $exception->getMessage()]);
                }
            });
        }

        return response()->json(['message' => 'If the number is known, a code has been sent.']);
    }

    public function verify(Request $request): JsonResponse
    {
        if (! $this->otp->enabled()) {
            return $this->error('Sign-in by text message is disabled.', 'disabled', 404);
        }

        $input = $request->validate(['phone' => ['required', 'string', 'max:32'], 'token' => ['required', 'string', 'max:16']]);
        $phone = $this->otp->normalize((string) $input['phone']);
        $userId = $phone === null ? null : $this->otp->consume($phone, PhoneOtpService::SIGN_IN, (string) $input['token']);
        $user = $phone === null || $userId === null ? null : $this->otp->accountFor($phone);

        if ($user === null || (string) $user->getAuthIdentifier() !== (string) $userId) {
            return $this->error(__('auth.link_expired'), 'invalid_token', 401);
        }
        if (! empty($user->is_blocked)) {
            return $this->error(__('auth.login_failed'), 'user_blocked', 403);
        }
        if (AccountBan::isBanned($user)) {
            return $this->banned($user);
        }

        $this->audit->log(AuditLogger::SMS_OTP_USED, $user, null, [], $request);

        if ($request->hasSession()) {
            $request->session()->regenerate();

            foreach ((array) config('sanctum.guard', []) as $name) {
                $guard = $this->auth->guard($name);
                if ($guard instanceof SessionGuard) {
                    $guard->login($user);
                    break;
                }
            }

            return response()->json(['message' => __('auth.login_success'), 'aal' => AuthSession::AAL1, 'user' => $this->userPayload($user)]);
        }

        $session = $this->sessions->start($request, $user, ['kind' => AuthSession::KIND_TOKEN, 'method' => 'otp']);

        return response()->json($this->tokens->issue($session, $user) + ['aal' => $session->aal, 'user' => $this->userPayload($user)]);
    }

    public function challenge(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();
        $phone = $this->otp->enabled() ? $this->otp->normalize((string) ($user->phone ?? '')) : null;

        if ($phone === null) {
            return $this->error('The profile has no phone number in the international format (+33612345678).', 'invalid_phone', 422);
        }

        try {
            $this->otp->send($phone, PhoneOtpService::VERIFY, $user);
        } catch (Throwable $exception) {
            $this->log->error('supabase-auth: SMS could not be sent', ['error' => $exception->getMessage()]);

            return $this->error('The code could not be sent.', 'sms_failed', 503);
        }

        $this->audit->log(AuditLogger::SMS_OTP_SENT, $user, null, ['purpose' => PhoneOtpService::VERIFY], $request);

        return response()->json(['message' => 'A code has been sent to the number of the profile.']);
    }

    public function confirm(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();
        $token = (string) $request->validate(['token' => ['required', 'string', 'max:16']])['token'];
        $phone = $this->otp->enabled() ? $this->otp->normalize((string) ($user->phone ?? '')) : null;
        $userId = $phone === null ? null : $this->otp->consume($phone, PhoneOtpService::VERIFY, $token);

        if ($userId === null || (string) $userId !== (string) $user->getAuthIdentifier()) {
            return $this->error(__('auth.link_expired'), 'invalid_token', 401);
        }

        $this->otp->markVerified($user);
        $this->audit->log(AuditLogger::PHONE_VERIFIED, $user, null, [], $request);

        return response()->json(['message' => 'The phone number is verified.', 'phone_verified' => true]);
    }
}
