<?php

namespace App\Http\Controllers\Auth;

use App\Helpers\ResponseServer;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GenerateLinkController;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Services\ForgotPasswordUserService;
use App\Services\ResetPasswordService;
use App\Services\SecondFactorSession;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class ForgotPasswordController extends Controller
{
    public function __construct(
        protected ForgotPasswordUserService $forgotPasswordUserService,
        protected ResetPasswordService $resetPasswordService,
    ) {}

    /**
     * Always answers "if this address exists, a link was sent": the response
     * must not reveal whether the account exists or is verified (VULN-016).
     */
    public function index(ForgotPasswordRequest $request)
    {
        $email = (string) $request->input('email');
        $user = $this->forgotPasswordUserService->getUser($email);

        if ($user && $user->hasVerifiedEmail()) {
            $token = $this->forgotPasswordUserService->createToken($email);
            GenerateLinkController::sendResetPasswordEmailVerify(app()->getLocale(), $user, $token);
        }

        return ResponseServer::resetLinkSent();
    }

    public function reset(ResetPasswordRequest $request)
    {
        try {
            $validatedData = $request->validated();

            // Cas 1 : changement de mot de passe par un utilisateur connecté.
            if ($request->has('current_password')) {
                $user = $request->user();

                if (! $user) {
                    return ResponseServer::unauthorization();
                }

                // This route is outside the second-factor gate (the e-mailed
                // link uses it too): a session that only knows the password
                // must not change it and lock the owner out.
                if (SecondFactorSession::isPending($request, $user)) {
                    return response()->json(['message' => __('auth.otp_required'), 'otp_required' => true], 403);
                }

                if (! Hash::check($validatedData['current_password'], $user->password)) {
                    return ResponseServer::errorChangePassword('Le mot de passe actuel est incorrect', 422);
                }

                if ($validatedData['current_password'] === $validatedData['password']) {
                    return ResponseServer::errorChangePassword('Le nouveau mot de passe doit être différent de l\'actuel', 422);
                }

                $this->resetPasswordService->updateUserPassword($user, $validatedData['password']);

                return ResponseServer::passwordResetSuccess();
            }

            // Cas 2 : réinitialisation par lien reçu par email.
            $email = (string) $validatedData['email'];
            $tokenStatus = $this->resetPasswordService->validateToken($email, (string) $validatedData['token']);

            if ($tokenStatus === 'expired') {
                return ResponseServer::expiredToken();
            }

            $user = $tokenStatus === 'valid' ? $this->forgotPasswordUserService->getUser($email) : null;

            // Unknown address, unverified account and bad token all look the same.
            if (! $user || ! $user->hasVerifiedEmail()) {
                return ResponseServer::invalidToken();
            }

            $this->resetPasswordService->updateUserPassword($user, $validatedData['password']);
            $this->resetPasswordService->deleteToken($email);

            return ResponseServer::passwordResetSuccess();
        } catch (\Throwable $e) {
            Log::error('Password reset failed', ['exception' => $e]);

            return ResponseServer::serverError();
        }
    }
}
