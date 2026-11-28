<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Contracts\AccountFlows;
use SupabaseLaravel\Auth\Exceptions\AnonymousSignInRefused;
use SupabaseLaravel\Auth\Http\Requests\SignupRequest;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\FlowState;
use SupabaseLaravel\Auth\Services\AnonymousUserService;
use SupabaseLaravel\Auth\Services\AuditLogger;
use SupabaseLaravel\Auth\Services\PkceService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Services\TokenService;
use SupabaseLaravel\Auth\Settings\AuthSettings;
use SupabaseLaravel\Auth\Support\Users;

/**
 * POST /auth/v1/signup {email, password, data?} — supabase-js `signUp`.
 *
 * The account is created by the application (AccountFlows): its hooks, its
 * default role, its confirmation e-mail, the limit of accounts of the
 * project. The answer follows GoTrue:
 *   - the address must be confirmed (the user model is a MustVerifyEmail):
 *     200 with the user and `confirmation_sent_at`, no session. A taken
 *     address gets the SAME answer and no e-mail: nothing tells whether an
 *     address has an account. That answer is built from the request alone,
 *     with a random `id` (the real one is in the session, once confirmed).
 *     With a `code_challenge`, the confirmation ends with a PKCE code
 *     (GET /auth/v1/verify, `type=signup`);
 *   - no confirmation: 200 with the session and its user; a taken address
 *     is refused (422 `user_already_exists`), as GoTrue does.
 *
 * POST /auth/v1/signup {data?} — supabase-js `signInAnonymously`: neither
 * an e-mail nor a phone. An anonymous user and its session, once an
 * administrator allowed it (`enable_anonymous_sign_ins`, else 422
 * `anonymous_provider_disabled`, the answer of GoTrue).
 */
class SignupController extends Controller
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly TokenService $tokens,
        private readonly AuditLogger $audit,
        private readonly PkceService $pkce,
        private readonly AnonymousUserService $anonymousUsers,
        private readonly AuthSettings $settings,
    ) {}

    public function __invoke(SignupRequest $request): JsonResponse
    {
        if ($request->isAnonymous()) {
            return $this->anonymous($request);
        }

        if (! app()->bound(AccountFlows::class)) {
            return $this->error('Sign-up is not available.', 'disabled', 404, 'signup_disabled');
        }

        $email = Str::lower(trim((string) $request->input('email')));
        $password = (string) $request->input('password');
        $metadata = $request->metadata();
        $confirms = $this->confirmsEmail();

        if (Users::findByEmail($email) !== null) {
            return $confirms ? $this->awaitingConfirmation($email, $metadata, $password) : $this->taken();
        }

        try {
            $user = app(AccountFlows::class)->register($email, $password, $metadata, $request);
        } catch (UniqueConstraintViolationException) {
            // Two sign-ups of one address at once: the other one created it.
            return $confirms ? $this->awaitingConfirmation($email, $metadata, null) : $this->taken();
        }

        $this->audit->log(AuditLogger::SIGNUP, $user, null, [], $request);

        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            $challenge = $this->pkce->challenge($request);

            if ($challenge !== null) {
                $this->pkce->begin($user, FlowState::EMAIL_SIGNUP, 'email', $challenge, (int) config('auth.verification.expire', 60) * 60);
            }

            return $this->awaitingConfirmation($email, $metadata, null);
        }

        $session = $this->sessions->start($request, $user, ['kind' => AuthSession::KIND_TOKEN, 'method' => 'password']);

        return response()->json($this->tokens->issue($session, $user) + [
            'aal' => $session->aal,
            'user' => $this->userPayload($user),
        ]);
    }

    private function anonymous(SignupRequest $request): JsonResponse
    {
        if (! $this->settings->anonymousSignInsEnabled()) {
            return $this->error('Anonymous sign-ins are disabled', 'anonymous_provider_disabled', 422, 'anonymous_provider_disabled');
        }

        try {
            $user = $this->anonymousUsers->create($request->metadata());
        } catch (AnonymousSignInRefused $exception) {
            return $this->error($exception->getMessage(), 'signup_refused', 403, 'signup_disabled');
        }

        $this->audit->log(AuditLogger::SIGNUP, $user, null, ['provider' => AnonymousUserService::PROVIDER], $request);

        $session = $this->sessions->start($request, $user, ['kind' => AuthSession::KIND_TOKEN, 'method' => AnonymousUserService::PROVIDER]);

        return response()->json($this->tokens->issue($session, $user) + [
            'aal' => $session->aal,
            'user' => $this->userPayload($user),
        ]);
    }

    /**
     * The answer of a sign-up waiting for its confirmation, the same for a
     * new and for a taken address. `$password` is given when no account was
     * created: it is hashed all the same, so both cases cost the same.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function awaitingConfirmation(string $email, array $metadata, ?string $password): JsonResponse
    {
        if ($password !== null) {
            Hash::make($password);
        }

        $now = now()->format(DATE_ATOM);

        return response()->json([
            'id' => (string) Str::uuid(),
            'aud' => (string) config('supabase-auth.jwt.audience', 'authenticated'),
            'role' => 'authenticated',
            'email' => $email,
            'phone' => '',
            'confirmation_sent_at' => $now,
            'app_metadata' => ['provider' => 'email', 'providers' => ['email']],
            'user_metadata' => (object) $metadata,
            'identities' => [],
            'is_anonymous' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function taken(): JsonResponse
    {
        return $this->error('This address already belongs to an account.', 'already_registered', 422);
    }

    /**
     * Whether a new account must confirm its address before it signs in.
     */
    private function confirmsEmail(): bool
    {
        $provider = Users::provider();

        return $provider instanceof EloquentUserProvider && $provider->createModel() instanceof MustVerifyEmail;
    }
}
