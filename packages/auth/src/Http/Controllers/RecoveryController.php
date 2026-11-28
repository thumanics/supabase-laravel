<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Controllers;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\JsonResponse;
use Psr\Log\LoggerInterface;
use SupabaseLaravel\Auth\Contracts\AccountFlows;
use SupabaseLaravel\Auth\Http\Requests\RecoverRequest;
use SupabaseLaravel\Auth\Models\FlowState;
use SupabaseLaravel\Auth\Services\AuditLogger;
use SupabaseLaravel\Auth\Services\EmailChangeService;
use SupabaseLaravel\Auth\Services\PkceService;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\Users;
use Throwable;

/**
 * POST /auth/v1/recover {email}        supabase-js `resetPasswordForEmail`
 * POST /auth/v1/resend  {type, email}  supabase-js `resend` (`signup`, `email_change`)
 *
 * `email_change` mails one more link to the NEW address of the pending
 * change; the link already sent keeps working (EmailChangeService::resend):
 * anybody may call this route with the address of somebody else.
 *
 * Both always answer 200 `{}`: nothing tells whether the address has an
 * account, is confirmed, blocked or banned. The e-mail leaves once the
 * answer is gone, so a known address does not answer later than an unknown
 * one. The e-mails are those of the application (AccountFlows), with the
 * links its front end already follows; with a `code_challenge` (PKCE), the
 * link opens GET /auth/v1/verify, which sends the browser to `redirect_to`
 * with `?code=`.
 */
class RecoveryController extends Controller
{
    public function __construct(
        private readonly EmailChangeService $emailChanges,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $log,
        private readonly PkceService $pkce,
    ) {}

    public function recover(RecoverRequest $request): JsonResponse
    {
        $user = $this->account((string) $request->input('email'));

        if ($user !== null && app()->bound(AccountFlows::class)) {
            $challenge = $this->pkce->challenge($request);
            $redirectTo = $this->redirectTo($request);

            $this->afterResponse(function () use ($user, $challenge, $redirectTo): void {
                $this->track($user, FlowState::RECOVERY, $challenge, (int) config('auth.passwords.users.expire', 60) * 60);
                app(AccountFlows::class)->sendRecovery($user, $redirectTo);
                $this->audit->log(AuditLogger::RECOVERY_REQUESTED, $user);
            });
        }

        return response()->json((object) []);
    }

    public function resend(RecoverRequest $request): JsonResponse
    {
        $user = $this->account((string) $request->input('email'));

        if ($user === null) {
            return response()->json((object) []);
        }

        if ($request->input('type') === 'email_change') {
            $this->afterResponse(fn () => $this->emailChanges->resend($user));
        } elseif (app()->bound(AccountFlows::class) && $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            $challenge = $this->pkce->challenge($request);
            $redirectTo = $this->redirectTo($request);

            $this->afterResponse(function () use ($user, $challenge, $redirectTo): void {
                $this->track($user, FlowState::EMAIL_SIGNUP, $challenge, (int) config('auth.verification.expire', 60) * 60);
                app(AccountFlows::class)->sendConfirmation($user, $redirectTo);
            });
        }

        return response()->json((object) []);
    }

    /**
     * A challenge starts the PKCE flow the link ends (GET /auth/v1/verify
     * then redirects with `?code=`); a request without one forgets the
     * flow a previous request started, so its link ends like any other.
     *
     * @param  array{challenge: string, method: string}|null  $challenge
     */
    private function track(Authenticatable $user, string $authenticationMethod, ?array $challenge, int $ttlSeconds): void
    {
        if ($challenge === null) {
            $this->pkce->forget($user, $authenticationMethod);
        } else {
            $this->pkce->begin($user, $authenticationMethod, 'email', $challenge, $ttlSeconds);
        }
    }

    /**
     * Where the link of a PKCE flow sends the browser back (supabase-js puts
     * `redirect_to` in the query string); checked against the allow list
     * when the link is built.
     */
    private function redirectTo(RecoverRequest $request): ?string
    {
        $redirectTo = $request->input('redirect_to');

        return is_string($redirectTo) && $redirectTo !== '' ? $redirectTo : null;
    }

    /**
     * The account an e-mail may be sent to: known, neither blocked nor banned.
     */
    private function account(string $email): ?Authenticatable
    {
        $user = Users::findByEmail($email);

        return $user === null || ! empty($user->is_blocked) || AccountBan::isBanned($user) ? null : $user;
    }

    /**
     * Run once the answer has left. A failure is ours to see, never the
     * client's: it would tell the address is known.
     */
    private function afterResponse(Closure $send): void
    {
        $done = false;

        app()->terminating(function () use ($send, &$done): void {
            // A terminating callback stays registered where the application
            // outlives the request (tests, a long-running server).
            if ($done) {
                return;
            }
            $done = true;

            try {
                $send();
            } catch (Throwable $exception) {
                $this->log->error('supabase-auth: the e-mail could not be sent', ['error' => $exception->getMessage()]);
            }
        });
    }
}
