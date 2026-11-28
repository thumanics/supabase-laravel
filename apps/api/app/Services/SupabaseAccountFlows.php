<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Controllers\GenerateLinkController;
use App\Models\User;
use App\Services\AuthHooks\AuthHookListeners;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Contracts\AccountFlows;
use SupabaseLaravel\Auth\Support\UserRepresentation;

/**
 * The GoTrue endpoints of packages/auth (/auth/v1/signup, /recover, /resend,
 * /verify `recovery`, PUT /user) on the services POST /api/register,
 * /api/forgot-password and /api/reset-password already use: same account,
 * same e-mails, same tokens, same consequences.
 */
class SupabaseAccountFlows implements AccountFlows
{
    public function __construct(
        private readonly RegisterUserService $registration,
        private readonly ForgotPasswordUserService $forgotPassword,
        private readonly ResetPasswordService $resetPassword,
        private readonly AuthHookListeners $hooks,
    ) {}

    public function register(string $email, string $password, array $metadata, Request $request): Authenticatable
    {
        $firstName = $this->name($metadata['first_name'] ?? null) ?? $this->name(Str::before($email, '@')) ?? '';
        $lastName = $this->name($metadata['last_name'] ?? null) ?? '';

        // The "before user created" auth hook may refuse the sign-up (AuthHookRefused).
        $this->hooks->beforeUserCreated([
            'email' => $email,
            'first_name' => $firstName,
            'last_name' => $lastName,
        ], 'email', $request);

        // Creates the account with the `user` role and sends the confirmation
        // e-mail; the limit of accounts of the project is checked on creation.
        $user = $this->registration->createUser([
            'email' => $email,
            'password' => $password,
            'first_name' => $firstName,
            'last_name' => $lastName,
        ]);

        if ($metadata !== []) {
            UserRepresentation::mergeUserMetadata($user, $metadata);
        }

        return $user;
    }

    public function sendConfirmation(Authenticatable $user): void
    {
        if ($user instanceof User && ! $user->hasVerifiedEmail()) {
            GenerateLinkController::sendEmailVerify($user, app()->getLocale());
        }
    }

    public function sendRecovery(Authenticatable $user): void
    {
        if (! $user instanceof User || ! $user->hasVerifiedEmail()) {
            return;
        }

        $token = $this->forgotPassword->createToken($user->email);
        GenerateLinkController::sendResetPasswordEmailVerify(app()->getLocale(), $user, $token);
    }

    public function recoveryAccount(string $email, string $token): ?Authenticatable
    {
        if ($this->resetPassword->validateToken($email, $token) !== 'valid') {
            return null;
        }

        $user = $this->forgotPassword->getUser($email);

        // Unknown address, unverified account and bad token all look the same.
        return $user !== null && $user->hasVerifiedEmail() ? $user : null;
    }

    public function consumeRecoveryToken(string $email, string $token): bool
    {
        if ($this->resetPassword->validateToken($email, $token) !== 'valid') {
            return false;
        }

        // Of two requests with the same token, one deletes the row.
        return DB::table('password_reset_tokens')->where('email', $email)->delete() === 1;
    }

    public function changePassword(Authenticatable $user, string $password, Request $request): void
    {
        if ($user instanceof User) {
            // Deletes the API tokens and revokes the other device sessions.
            $this->resetPassword->updateUserPassword($user, $password);
        }
    }

    private function name(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        // users.first_name / last_name hold 50 characters.
        return mb_substr(trim($value), 0, 50);
    }
}
