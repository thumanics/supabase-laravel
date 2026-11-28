<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use SupabaseLaravel\Auth\Contracts\AccountFlows;
use SupabaseLaravel\Auth\Http\Requests\MagicLinkRequest;
use SupabaseLaravel\Auth\Http\Requests\VerifyRedirectRequest;
use SupabaseLaravel\Auth\Http\Requests\VerifyTokenRequest;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\OneTimeToken;
use SupabaseLaravel\Auth\Services\AuditLogger;
use SupabaseLaravel\Auth\Services\EmailChangeService;
use SupabaseLaravel\Auth\Services\InvitationService;
use SupabaseLaravel\Auth\Services\MagicLinkService;
use SupabaseLaravel\Auth\Services\PkceService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Services\TokenService;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\RedirectTarget;
use Throwable;

/**
 * POST /auth/v1/magiclink  {email}            -> always 200
 * POST /auth/v1/otp        {email} | {phone}  -> always 200 (supabase-js `signInWithOtp`)
 * POST /auth/v1/verify     {type, token, email} | {type, token_hash}
 *                                             -> browser: session cookie;
 *                                                token client: tokens;
 *                                                `email_change`: the user, no session.
 * GET  /auth/v1/verify     ?type&token&redirect_to
 *                                             -> the link opened in a browser: sent back
 *                                                with `?code=` (PKCE) or the tokens in
 *                                                the fragment (verifyRedirect).
 *
 * `type` of /verify (supabase-js `verifyOtp`):
 *   - `magiclink`, `email`, `signup`: the link of /magiclink or /otp; it
 *     also confirms the address of an account that never did. `signup`
 *     also takes the token of the confirmation e-mail of the application
 *     (AccountFlows), the one mailed after a sign-up asked with a PKCE
 *     challenge;
 *   - `invite`: the link of POST /auth/v1/admin/invite, with an optional
 *     `password` chosen by the invited person;
 *   - `recovery`: the token of the e-mail of POST /auth/v1/recover (the
 *     application's reset token, with its `email`) or the link of POST
 *     /auth/v1/admin/generate_link (`type=recovery`); the session it opens
 *     then sets the password with PUT /auth/v1/user;
 *   - `email_change`: the link sent to a new address by PUT /auth/v1/user.
 *     It changes the address and signs nobody in: the link proves that
 *     somebody reads the new address, not that they own the account. The
 *     answer is the user alone (what GoTrue answers when a confirmation
 *     gives no session) and every session of the account has ended.
 * The token goes in `token` with `email`, or alone in `token_hash`.
 */
class MagicLinkController extends Controller
{
    /** Types of /verify answered by the token of a magic link. */
    private const MAGIC_LINK_TYPES = ['magiclink', 'email', 'signup'];

    private const SIGNUP = 'signup';

    public function __construct(
        private readonly AuthFactory $auth,
        private readonly MagicLinkService $links,
        private readonly SessionManager $sessions,
        private readonly TokenService $tokens,
        private readonly InvitationService $invitations,
        private readonly EmailChangeService $emailChanges,
        private readonly AuditLogger $audit,
        private readonly PkceService $pkce,
    ) {}

    public function send(MagicLinkRequest $request): JsonResponse
    {
        if (! config('supabase-auth.magic_link.enabled', true)) {
            return $this->error('Magic links are disabled.', 'disabled', 404);
        }

        $this->links->send((string) $request->input('email'), $this->pkce->challenge($request), $this->redirectTo($request));

        return response()->json(['message' => 'If the address is known, a sign-in link has been sent.']);
    }

    /**
     * supabase-js `signInWithOtp`: `{phone}` is the sign-in by text message
     * (PhoneOtpController), `{email}` the magic link. `create_user` and
     * `data` are accepted and not used: an account is only created by a
     * sign-up or an invitation.
     */
    public function otp(Request $request): JsonResponse
    {
        if ($request->filled('phone') || ! $request->filled('email')) {
            return app(PhoneOtpController::class)->send($request);
        }

        if (! config('supabase-auth.magic_link.enabled', true)) {
            return $this->error('Magic links are disabled.', 'disabled', 404);
        }

        $email = (string) $request->validate(['email' => ['required', 'string', 'email', 'max:255']] + PkceService::rules())['email'];
        $challenge = $this->pkce->challenge($request);
        $redirectTo = $this->redirectTo($request);
        $sent = false;

        // Sent once the answer has left: a known address must not answer
        // later than an unknown one.
        app()->terminating(function () use ($email, $challenge, $redirectTo, &$sent): void {
            if ($sent) {
                return;
            }
            $sent = true;

            try {
                $this->links->send($email, $challenge, $redirectTo);
            } catch (Throwable $exception) {
                Log::error('supabase-auth: the magic link could not be sent', ['error' => $exception->getMessage()]);
            }
        });

        return response()->json((object) []);
    }

    public function verify(VerifyTokenRequest $request): JsonResponse
    {
        $type = (string) $request->input('type');
        $token = $request->token();
        $email = $request->email();

        // Looked at before it is spent: a blocked or banned account keeps
        // its link for later.
        $user = $this->peek($type, $token, $email);

        if ($user === null) {
            return $this->error(__('auth.link_expired'), 'invalid_token', 401);
        }

        // An invitation is void once the account was confirmed another way
        // (e-mail verification, password reset, magic link...): it must not
        // overwrite the password the person chose since.
        if ($type === OneTimeToken::INVITE && ! $this->invitations->isPending($user)) {
            $this->invitations->forgetPendingLinks($user);

            return $this->error(__('auth.link_expired'), 'invalid_token', 401);
        }

        if (! empty($user->is_blocked)) {
            return $this->error(__('auth.login_failed'), 'user_blocked', 403);
        }

        if (AccountBan::isBanned($user)) {
            return $this->banned($user);
        }

        $password = $request->filled('password') ? (string) $request->input('password') : null;

        // The link is spent and the account confirmed together, or not at all.
        $user = DB::transaction(fn (): ?Authenticatable => $this->consume($type, $token, $email, $password));

        if ($user === null) {
            return $this->error(__('auth.link_expired'), 'invalid_token', 401);
        }

        if ($type === 'recovery') {
            $this->audit->log(AuditLogger::RECOVERY_USED, $user, null, [], $request);
        }

        if ($type === OneTimeToken::EMAIL_CHANGE) {
            return response()->json([
                'message' => __('supabase-auth::mail.email_changed_done'),
                'user' => $this->userPayload($user),
            ]);
        }

        if ($request->hasSession()) {
            $request->session()->regenerate();
            foreach ((array) config('sanctum.guard', []) as $name) {
                $guard = $this->auth->guard($name);
                if ($guard instanceof SessionGuard) {
                    // Fires Login: the browser row is opened by StartSessionOnLogin.
                    $guard->login($user);
                    break;
                }
            }

            return response()->json([
                'message' => __('auth.login_success'),
                'aal' => AuthSession::AAL1,
                'user' => $this->userPayload($user),
            ]);
        }

        $session = $this->sessions->start($request, $user, [
            'kind' => AuthSession::KIND_TOKEN,
            'method' => in_array($type, self::MAGIC_LINK_TYPES, true) ? 'otp' : $type,
        ]);

        return response()->json($this->tokens->issue($session, $user) + [
            'aal' => $session->aal,
            'user' => $this->userPayload($user),
        ]);
    }

    /**
     * GET /auth/v1/verify?token&type&redirect_to — the link of an e-mail
     * opened in a browser (GoTrue verifyGet). The link is spent like with
     * POST /verify, then the browser is sent to `redirect_to` (when it is
     * on `redirect_allow_list`, else the default page):
     *   - PKCE (the sign-in was asked with a `code_challenge`): `?code=`,
     *     traded with the verifier at POST /token?grant_type=pkce;
     *   - otherwise (implicit flow): the tokens in the fragment
     *     (`#access_token=...&refresh_token=...&type=`);
     *   - `email_change`: `#message=...`, no session;
     *   - a refusal: `#error=...&error_code=...&error_description=...`
     *     (in the query string too for a PKCE flow).
     */
    public function verifyRedirect(VerifyRedirectRequest $request): RedirectResponse
    {
        $type = (string) $request->query('type');
        $token = $request->token();
        $email = $request->email();
        $redirectTo = RedirectTarget::resolve($request->query('redirect_to'), $this->defaultRedirect($type));

        $user = $this->peek($type, $token, $email);

        if ($user === null || ($type === OneTimeToken::INVITE && ! $this->invitations->isPending($user))) {
            return $this->redirectError($redirectTo, false, 'otp_expired', 'Email link is invalid or has expired', 'access_denied');
        }

        $method = PkceService::methodForVerifyType($type);
        $flow = $method === null ? null : $this->pkce->pending($user, $method);

        if (! empty($user->is_blocked) || AccountBan::isBanned($user)) {
            return $this->redirectError($redirectTo, $flow !== null, 'user_banned', 'User is banned', 'access_denied');
        }

        $user = DB::transaction(fn (): ?Authenticatable => $this->consume($type, $token, $email, null));

        if ($user === null) {
            return $this->redirectError($redirectTo, $flow !== null, 'otp_expired', 'Email link is invalid or has expired', 'access_denied');
        }

        if ($type === 'recovery') {
            $this->audit->log(AuditLogger::RECOVERY_USED, $user, null, [], $request);
        }

        if ($type === OneTimeToken::EMAIL_CHANGE) {
            return redirect()->away(RedirectTarget::withFragment($redirectTo, [
                'message' => __('supabase-auth::mail.email_changed_done'),
                'type' => OneTimeToken::EMAIL_CHANGE,
            ]), 303);
        }

        if ($flow !== null) {
            $code = $this->pkce->issueAuthCode($flow, $user);

            return $code === null
                ? $this->redirectError($redirectTo, true, 'flow_state_not_found', 'No valid flow state found for user.', 'invalid_request')
                : redirect()->away(RedirectTarget::withQuery($redirectTo, ['code' => $code]), 303);
        }

        $session = $this->sessions->start($request, $user, [
            'kind' => AuthSession::KIND_TOKEN,
            'method' => in_array($type, self::MAGIC_LINK_TYPES, true) ? 'otp' : $type,
        ]);
        $tokens = $this->tokens->issue($session, $user);

        return redirect()->away(RedirectTarget::withFragment($redirectTo, [
            'access_token' => $tokens['access_token'],
            'expires_at' => $tokens['expires_at'],
            'expires_in' => $tokens['expires_in'],
            'refresh_token' => $tokens['refresh_token'],
            'token_type' => $tokens['token_type'],
            'type' => $type,
        ]), 303);
    }

    /**
     * The page a link of this type opens when no allowed `redirect_to` was given.
     */
    private function defaultRedirect(string $type): string
    {
        return (string) match ($type) {
            OneTimeToken::INVITE => config('supabase-auth.invite.redirect'),
            OneTimeToken::EMAIL_CHANGE => config('supabase-auth.email_change.redirect'),
            default => config('supabase-auth.magic_link.redirect'),
        };
    }

    /**
     * A refused link, the way GoTrue sends it back: in the fragment, and in
     * the query string too for a PKCE flow (the client reads it there).
     */
    private function redirectError(string $redirectTo, bool $pkce, string $errorCode, string $description, string $error): RedirectResponse
    {
        $params = ['error' => $error, 'error_code' => $errorCode, 'error_description' => $description];
        $url = $pkce ? RedirectTarget::withQuery($redirectTo, $params) : $redirectTo;

        return redirect()->away(RedirectTarget::withFragment($url, $params), 303);
    }

    /**
     * `redirect_to` of the request (supabase-js sends it in the query
     * string, `emailRedirectTo`), or null.
     */
    private function redirectTo(Request $request): ?string
    {
        $redirectTo = $request->input('redirect_to');

        return is_string($redirectTo) && $redirectTo !== '' ? $redirectTo : null;
    }

    /**
     * The account a still usable token belongs to; nothing is spent. A
     * `signup` token is a link of the package first, then the token of the
     * confirmation e-mail of the application (AccountFlows).
     */
    private function peek(string $type, string $token, ?string $email): ?Authenticatable
    {
        if ($type === 'recovery') {
            // A link of POST /auth/v1/admin/generate_link first, then the
            // reset token of the application (which needs the address).
            return $this->links->peek($token, $email, OneTimeToken::RECOVERY)
                ?? ($email !== null && app()->bound(AccountFlows::class)
                    ? app(AccountFlows::class)->recoveryAccount($email, $token)
                    : null);
        }

        if ($type === OneTimeToken::EMAIL_CHANGE) {
            return $this->emailChanges->peek($token, $email);
        }

        $user = $this->links->peek($token, $email, $this->tokenType($type));

        if ($user === null && $type === self::SIGNUP && app()->bound(AccountFlows::class)) {
            return app(AccountFlows::class)->confirmationAccount($token, $email);
        }

        return $user;
    }

    private function consume(string $type, string $token, ?string $email, ?string $password): ?Authenticatable
    {
        if ($type === 'recovery' && $this->links->peek($token, $email, OneTimeToken::RECOVERY) !== null) {
            $user = $this->links->consume($token, $email, OneTimeToken::RECOVERY);

            // Following the link proves the address, as the magic link does.
            if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
                $this->invitations->forgetPendingLinks($user);
            }

            return $user;
        }

        if ($type === 'recovery') {
            $flows = app(AccountFlows::class);
            $user = $flows->recoveryAccount((string) $email, $token);

            return $user !== null && $flows->consumeRecoveryToken((string) $email, $token) ? $user : null;
        }

        if ($type === OneTimeToken::EMAIL_CHANGE) {
            return $this->emailChanges->confirm($token, $email);
        }

        if ($type === self::SIGNUP && $this->links->peek($token, $email, OneTimeToken::MAGIC_LINK) === null && app()->bound(AccountFlows::class)) {
            $user = app(AccountFlows::class)->confirmEmail($token, $email);

            if ($user !== null) {
                $this->invitations->forgetPendingLinks($user);
            }

            return $user;
        }

        $user = $this->links->consume($token, $email, $this->tokenType($type));

        if ($user === null) {
            return null;
        }

        if ($type === OneTimeToken::INVITE) {
            $this->invitations->accept($user, $password);
        } elseif ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            $this->invitations->forgetPendingLinks($user);
        }

        return $user;
    }

    private function tokenType(string $type): string
    {
        return $type === OneTimeToken::INVITE ? OneTimeToken::INVITE : OneTimeToken::MAGIC_LINK;
    }
}
