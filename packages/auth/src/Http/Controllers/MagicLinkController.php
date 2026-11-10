<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\JsonResponse;
use SupabaseLaravel\Auth\Http\Requests\MagicLinkRequest;
use SupabaseLaravel\Auth\Http\Requests\VerifyTokenRequest;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\OneTimeToken;
use SupabaseLaravel\Auth\Services\InvitationService;
use SupabaseLaravel\Auth\Services\MagicLinkService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Services\TokenService;
use SupabaseLaravel\Auth\Support\AccountBan;

/**
 * POST /auth/v1/magiclink  {email}            -> always 200
 * POST /auth/v1/verify     {type, token, email} -> browser: session cookie;
 *                                                  token client: tokens.
 * `type` is `magiclink` or `invite` (the link of POST /auth/v1/admin/invite,
 * with an optional `password` chosen by the invited person).
 */
class MagicLinkController extends Controller
{
    public function __construct(
        private readonly AuthFactory $auth,
        private readonly MagicLinkService $links,
        private readonly SessionManager $sessions,
        private readonly TokenService $tokens,
        private readonly InvitationService $invitations,
    ) {}

    public function send(MagicLinkRequest $request): JsonResponse
    {
        if (! config('supabase-auth.magic_link.enabled', true)) {
            return $this->error('Magic links are disabled.', 'disabled', 404);
        }

        $this->links->send((string) $request->input('email'));

        return response()->json(['message' => 'If the address is known, a sign-in link has been sent.']);
    }

    public function verify(VerifyTokenRequest $request): JsonResponse
    {
        $type = (string) $request->input('type');
        $user = $this->links->consume((string) $request->input('token'), (string) $request->input('email'), $type);

        if ($user === null) {
            return $this->error(__('auth.link_expired'), 'invalid_token', 401);
        }

        if (! empty($user->is_blocked)) {
            return $this->error(__('auth.login_failed'), 'user_blocked', 403);
        }

        if (AccountBan::isBanned($user)) {
            return $this->banned($user);
        }

        if ($type === OneTimeToken::INVITE) {
            $this->invitations->accept($user, $request->filled('password') ? (string) $request->input('password') : null);
        } elseif ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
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

        $session = $this->sessions->start($request, $user, ['kind' => AuthSession::KIND_TOKEN]);

        return response()->json($this->tokens->issue($session, $user) + [
            'aal' => $session->aal,
            'user' => $this->userPayload($user),
        ]);
    }
}
