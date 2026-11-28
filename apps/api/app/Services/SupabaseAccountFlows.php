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
use SupabaseLaravel\Auth\Models\FlowState;
use SupabaseLaravel\Auth\Services\MagicLinkService;
use SupabaseLaravel\Auth\Services\PkceService;
use SupabaseLaravel\Auth\Support\RedirectTarget;
use SupabaseLaravel\Auth\Support\UserRepresentation;

/**
 * The GoTrue endpoints of packages/auth (/auth/v1/signup, /recover, /resend,
 * /verify `signup` and `recovery`, PUT /user) on the services POST
 * /api/register, /api/forgot-password and /api/reset-password already use:
 * same account, same e-mails, same tokens, same consequences. A flow asked
 * with a PKCE challenge gets the GoTrue link (GET /auth/v1/verify, then
 * `redirect_to?code=`) instead of the page of the front; without one, the
 * links are those of the front.
 */
class SupabaseAccountFlows implements AccountFlows
{
    public function __construct(
        private readonly RegisterUserService $registration,
        private readonly ForgotPasswordUserService $forgotPassword,
        private readonly ResetPasswordService $resetPassword,
        private readonly AuthHookListeners $hooks,
        private readonly PkceService $pkce,
        private readonly EmailConfirmationTokens $confirmations,
    ) {}

    /**
     * A sign-up asked with a PKCE challenge gets the GoTrue confirmation
     * link (GET /auth/v1/verify), whose flow the caller starts once the
     * account exists; otherwise the e-mail of POST /api/register.
     */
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

        $pkce = $this->pkce->challenge($request) !== null;

        // Creates the account with the `user` role and sends the confirmation
        // e-mail; the limit of accounts of the project is checked on creation.
        $user = $this->registration->createUser([
            'email' => $email,
            'password' => $password,
            'first_name' => $firstName,
            'last_name' => $lastName,
        ], sendVerification: ! $pkce);

        if ($metadata !== []) {
            UserRepresentation::mergeUserMetadata($user, $metadata);
        }

        if ($pkce) {
            GenerateLinkController::sendEmailVerify($user, 'fr', verificationUrl: $this->confirmationLink($user, $this->redirectTo($request)));
        }

        return $user;
    }

    public function sendConfirmation(Authenticatable $user, ?string $redirectTo = null): void
    {
        if ($user instanceof User && ! $user->hasVerifiedEmail()) {
            $url = $this->pkce->pending($user, FlowState::EMAIL_SIGNUP) === null ? null : $this->confirmationLink($user, $redirectTo);

            GenerateLinkController::sendEmailVerify($user, app()->getLocale(), verificationUrl: $url);
        }
    }

    /**
     * The reset token is looked up by its address: the GoTrue link of a
     * PKCE flow carries `email` too.
     */
    public function sendRecovery(Authenticatable $user, ?string $redirectTo = null): void
    {
        if (! $user instanceof User || ! $user->hasVerifiedEmail()) {
            return;
        }

        $token = $this->forgotPassword->createToken($user->email);
        $url = $this->pkce->pending($user, FlowState::RECOVERY) === null
            ? null
            : $this->verifyLink('recovery', ['token' => $token, 'email' => $user->email], $redirectTo);

        GenerateLinkController::sendResetPasswordEmailVerify(app()->getLocale(), $user, $token, $url);
    }

    public function confirmationAccount(string $token, ?string $email): ?Authenticatable
    {
        return $this->confirmations->account($token, $email);
    }

    public function confirmEmail(string $token, ?string $email): ?Authenticatable
    {
        return $this->confirmations->consume($token, $email);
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

    private function confirmationLink(User $user, ?string $redirectTo): string
    {
        return $this->verifyLink('signup', ['token' => $this->confirmations->issue($user)], $redirectTo);
    }

    /**
     * The GoTrue link of a PKCE flow: GET /auth/v1/verify spends the token,
     * then sends the browser to `redirect_to` (when it is on the allow list,
     * else the default page) with `?code=`.
     *
     * @param  array<string, string>  $params
     */
    private function verifyLink(string $type, array $params, ?string $redirectTo): string
    {
        return MagicLinkService::verifyEndpoint().'?'.http_build_query(['token' => $params['token'], 'type' => $type] + $params + [
            'redirect_to' => RedirectTarget::resolve($redirectTo, (string) config('supabase-auth.magic_link.redirect')),
        ]);
    }

    /**
     * `redirect_to` of the request (supabase-js `emailRedirectTo`, in the query string).
     */
    private function redirectTo(Request $request): ?string
    {
        $redirectTo = $request->input('redirect_to');

        return is_string($redirectTo) && $redirectTo !== '' ? $redirectTo : null;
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
