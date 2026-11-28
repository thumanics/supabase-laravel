<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use SupabaseLaravel\Auth\Contracts\AccountFlows;
use SupabaseLaravel\Auth\Http\Middleware\EnsureAal2;
use SupabaseLaravel\Auth\Http\Requests\UpdateUserRequest;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Services\AuditLogger;
use SupabaseLaravel\Auth\Services\EmailChangeService;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Services\PhoneOtpService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Support\UserRepresentation;

/**
 * GET /auth/v1/user — supabase-js `getUser()`: the GoTrue user object at the
 * top level, with what this project adds about the session (`session_id`,
 * `aal`, `mfa_required`) and the factors of the account.
 *
 * PUT /auth/v1/user — supabase-js `updateUser()`:
 *   - `data` is merged into `user_metadata` (a null removes a key);
 *   - `phone` replaces the number of the profile, which must be verified again;
 *   - `password`, `email` and a `phone` that changes need a recent
 *     authentication (the rule of `auth.reauth`): each of them is a way to
 *     sign in. The address only changes once the link e-mailed to the new
 *     one is followed (POST /auth/v1/verify, `type=email_change`).
 * An account that must use a second factor writes nothing before aal2.
 *
 * An anonymous user (signInAnonymously) becomes a permanent one by linking
 * an address: `email` (and optionally `password` in the same request) is
 * accepted without a reauthentication, and the flag `is_anonymous` is
 * cleared once the link mailed to the address is followed. A `password`
 * alone is refused (422 `validation_failed`), as GoTrue does.
 */
class UserController extends Controller
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly MfaService $mfa,
        private readonly EmailChangeService $emailChanges,
        private readonly PhoneOtpService $phones,
        private readonly AuditLogger $audit,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();

        return response()->json($this->payload($request, $user));
    }

    public function update(UpdateUserRequest $request): JsonResponse
    {
        /** @var Authenticatable $user */
        $user = $request->user();
        $session = $this->sessions->current($request);

        // Password accepted, second factor still awaited: nothing of the
        // account is written (the number of the profile signs in too).
        if ($request->attributes->get('auth.mfa_required', false)
            && $request->attributes->get(SessionManager::ATTRIBUTE_AAL) !== AuthSession::AAL2) {
            return EnsureAal2::refuse();
        }

        $password = $request->filled('password') ? (string) $request->input('password') : null;
        $email = $request->filled('email') ? (string) $request->input('email') : null;
        if ($email !== null && strcasecmp($email, (string) ($user->email ?? '')) === 0) {
            $email = null;
        }

        $phone = null;
        if ($request->has('phone')) {
            $phone = trim((string) $request->input('phone'));
            if ($phone !== '' && ($phone = $this->phones->normalize($phone)) === null) {
                return $this->error('The phone number must be in the international format (+33612345678).', 'invalid_phone', 422);
            }
        }
        $phoneChanges = $request->has('phone') && $user instanceof Model && (string) ($user->getAttribute('phone') ?? '') !== (string) $phone;
        $anonymous = UserRepresentation::isAnonymous($user);

        // GoTrue: an anonymous user links an address (or a number) first.
        if ($anonymous && $password !== null && $email === null && ! $phoneChanges) {
            return $this->error('Updating password of an anonymous user without an email or phone is not allowed', 'validation_failed', 422, 'validation_failed');
        }

        // Before anything is written: a refused request changes nothing.
        if ($password !== null || $email !== null || $phoneChanges) {
            $refusal = $this->sensitiveChangeRefusal($request, $session, $anonymous);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        if ($password !== null && Hash::check($password, (string) $user->getAuthPassword())) {
            return $this->error('The new password must be different from the current one.', 'same_password', 422);
        }

        $changed = [];

        if (is_array($request->input('data'))) {
            if (UserRepresentation::mergeUserMetadata($user, $request->input('data')) === null) {
                return $this->error('The user metadata is too large.', 'validation_failed', 422);
            }
            $changed[] = 'data';
        }

        if ($phoneChanges) {
            // A new number was never proven: sign-in by text message waits
            // for its verification.
            $user->forceFill(['phone' => $phone === '' ? null : $phone, 'phone_verified_at' => null])->save();
            $changed[] = 'phone';
        }

        if ($email !== null && $this->emailChanges->request($user, $email, afterResponse: true)) {
            $changed[] = 'email';
        }

        if ($password !== null) {
            $this->changePassword($request, $user, $password, $session);
            $changed[] = 'password';
        }

        if ($changed !== []) {
            $this->audit->log(AuditLogger::USER_UPDATED, $user, $session?->id, ['fields' => $changed], $request);
        }

        if ($user instanceof Model) {
            $user->refresh();
        }

        $payload = $this->payload($request, $user);

        if (in_array('email', $changed, true)) {
            // Answered whether the e-mail left or not (address already taken).
            $payload['new_email'] = strtolower(trim((string) $email));
            $payload['email_change_sent_at'] ??= now()->format(DATE_ATOM);
        }

        return response()->json($payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request, Authenticatable $user): array
    {
        $session = $this->sessions->current($request);
        $payload = UserRepresentation::withFactors($user, $this->mfa->factorsOf($user));
        $pending = $this->emailChanges->pending($user);

        if ($pending !== null) {
            $payload['new_email'] = $pending->relates_to;
            $payload['email_change_sent_at'] = $pending->getAttribute('created_at')?->format(DATE_ATOM);
        }

        return $payload + [
            'session_id' => $session?->id,
            'aal' => $request->attributes->get(SessionManager::ATTRIBUTE_AAL),
            'mfa_required' => (bool) $request->attributes->get('auth.mfa_required', false),
        ];
    }

    /**
     * A new password, address or phone number (once verified, a number
     * signs in by text message): never with a personal access token, and
     * only with a password or factor proven within the reauthentication
     * window (the same rule as the `auth.reauth` middleware). An anonymous
     * account has nothing to prove again (no password, no factor): its
     * session is its only credential, as in GoTrue.
     */
    private function sensitiveChangeRefusal(Request $request, ?AuthSession $session, bool $anonymous = false): ?JsonResponse
    {
        if ($request->attributes->get(SessionManager::ATTRIBUTE_ACCESS_TOKEN) !== null) {
            return response()->json([
                'message' => 'Not available with an access token.',
                'error' => 'reauth_required',
                'reauthentication_required' => true,
            ], 403);
        }

        $window = (int) config('supabase-auth.reauth.window_minutes', 5);

        if ($anonymous && $session !== null) {
            return null;
        }

        if ($session === null || ! $session->lastAuthenticatedAt()->gt(now()->subMinutes($window))) {
            return response()->json([
                'message' => __('auth.unauthorized'),
                'reauthentication_required' => true,
                'window_minutes' => $window,
            ], 403);
        }

        return null;
    }

    private function changePassword(Request $request, Authenticatable $user, string $password, ?AuthSession $session): void
    {
        if (app()->bound(AccountFlows::class)) {
            app(AccountFlows::class)->changePassword($user, $password, $request);
        } elseif ($user instanceof Model) {
            $user->forceFill(['password' => Hash::make($password)])->save();
            $this->sessions->revokeAll($user, $session?->id, 'password_changed');
        }

        $this->audit->log(AuditLogger::PASSWORD_CHANGED, $user, $session?->id, [], $request);
    }
}
