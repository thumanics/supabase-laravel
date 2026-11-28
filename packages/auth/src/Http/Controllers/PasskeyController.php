<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Http\Middleware\EnsureAal2;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Models\WebAuthnCredential;
use SupabaseLaravel\Auth\Services\AuditLogger;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Services\PasskeyService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Services\TokenService;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\Users;

/**
 * Passkeys (WebAuthn).
 *
 * Signed in, with a recent authentication:
 * - POST   /auth/v1/passkeys/options                 options for navigator.credentials.create()
 * - POST   /auth/v1/passkeys {credential, friendly_name?}   registers the passkey
 * - GET    /auth/v1/passkeys                         the passkeys of the account
 * - DELETE /auth/v1/passkeys/{id}
 *
 * Public:
 * - POST /auth/v1/passkeys/sign-in/options {email?}  {handle, options} for navigator.credentials.get()
 * - POST /auth/v1/passkeys/sign-in {handle, credential}   opens the session, like the magic link
 *
 * `credential` is the JSON form of the PublicKeyCredential the browser
 * returned (PublicKeyCredential.toJSON()): binary members base64url
 * encoded, as they are in the options. Off unless config
 * supabase-auth.webauthn.enabled.
 */
class PasskeyController extends Controller
{
    public function __construct(
        private readonly AuthFactory $auth,
        private readonly PasskeyService $passkeys,
        private readonly MfaService $mfa,
        private readonly SessionManager $sessions,
        private readonly TokenService $tokens,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->passkeys->enabled()) {
            return $this->disabled();
        }

        /** @var Authenticatable $user */
        $user = $request->user();

        return response()->json([
            'passkeys' => $this->passkeys->credentialsOf($user)->map(fn (WebAuthnCredential $passkey): array => $passkey->toPublic())->values()->all(),
        ]);
    }

    public function options(Request $request): JsonResponse
    {
        if (($refusal = $this->refusal($request)) !== null) {
            return $refusal;
        }

        /** @var Authenticatable $user */
        $user = $request->user();

        return response()->json(['options' => $this->passkeys->registrationOptions($user)]);
    }

    public function store(Request $request): JsonResponse
    {
        if (($refusal = $this->refusal($request)) !== null) {
            return $refusal;
        }

        $input = $request->validate([
            'credential' => ['required', 'array'],
            'friendly_name' => ['sometimes', 'nullable', 'string', 'max:128'],
        ]);

        /** @var Authenticatable $user */
        $user = $request->user();
        $passkey = $this->passkeys->register($user, (array) $input['credential'], PasskeyService::SCOPE_PASSKEY, $input['friendly_name'] ?? null);

        if ($passkey === null) {
            return $this->error('The passkey could not be registered. Ask for new options and try again.', 'invalid_passkey', 422);
        }

        $this->audit->log(AuditLogger::PASSKEY_REGISTERED, $user, $this->sessions->current($request)?->id, ['passkey_id' => $passkey->id], $request);

        return response()->json($passkey->toPublic(), 201);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        if (($refusal = $this->refusal($request)) !== null) {
            return $refusal;
        }

        /** @var Authenticatable $user */
        $user = $request->user();
        $passkey = WebAuthnCredential::query()->whereKey($id)->where('user_id', $user->getAuthIdentifier())->first();

        // The passkey of somebody else does not exist for this account.
        if ($passkey === null) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        $passkey->delete();
        $this->audit->log(AuditLogger::PASSKEY_DELETED, $user, $this->sessions->current($request)?->id, ['passkey_id' => $passkey->id], $request);

        // Without any passkey left the `webauthn` second factor could never
        // be satisfied again: it goes with the last one.
        if ($this->passkeys->credentialsOf($user)->isEmpty()) {
            MfaFactor::query()
                ->where('user_id', $user->getAuthIdentifier())
                ->where('type', MfaFactor::TYPE_WEBAUTHN)
                ->get()
                ->each(fn (MfaFactor $factor) => $this->mfa->unenroll($factor));
        }

        return response()->json(['message' => 'Passkey removed.', 'id' => $passkey->id]);
    }

    public function signInOptions(Request $request): JsonResponse
    {
        if (! $this->passkeys->enabled()) {
            return $this->disabled();
        }

        $input = $request->validate(['email' => ['sometimes', 'nullable', 'string', 'max:255']]);

        return response()->json($this->passkeys->signInOptions($input['email'] ?? null));
    }

    public function signIn(Request $request): JsonResponse
    {
        if (! $this->passkeys->enabled()) {
            return $this->disabled();
        }

        $input = $request->validate([
            'handle' => ['required', 'string', 'max:128'],
            'credential' => ['required', 'array'],
        ]);

        $passkey = $this->passkeys->signIn((string) $input['handle'], (array) $input['credential']);
        $user = $passkey === null ? null : Users::provider()->retrieveById($passkey->user_id);

        if ($passkey === null || $user === null) {
            $this->audit->log(AuditLogger::PASSKEY_FAILED, null, null, [], $request);

            return $this->error(__('auth.login_failed'), 'invalid_passkey', 401);
        }
        if (! empty($user->is_blocked)) {
            return $this->error(__('auth.login_failed'), 'user_blocked', 403);
        }
        if (AccountBan::isBanned($user)) {
            return $this->banned($user);
        }

        $this->audit->log(AuditLogger::PASSKEY_USED, $user, null, ['passkey_id' => $passkey->id], $request);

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

            return response()->json(['message' => __('auth.login_success'), 'aal' => AuthSession::AAL1, 'user' => $this->userPayload($user)]);
        }

        $session = $this->sessions->start($request, $user, ['kind' => AuthSession::KIND_TOKEN, 'method' => 'webauthn']);

        return response()->json($this->tokens->issue($session, $user) + ['aal' => $session->aal, 'user' => $this->userPayload($user)]);
    }

    /**
     * What stops a change to the passkeys of the account: the feature being
     * off, or a session that did not pass the second factor the account
     * requires. A passkey is also the `webauthn` second factor, so adding
     * one with a password alone would bypass the factors already there
     * (same rule as FactorController::store), and removing the last one
     * drops that factor.
     */
    private function refusal(Request $request): ?JsonResponse
    {
        if (! $this->passkeys->enabled()) {
            return $this->disabled();
        }

        if ($request->attributes->get('auth.mfa_required') === true
            && $request->attributes->get(SessionManager::ATTRIBUTE_AAL) !== AuthSession::AAL2) {
            return EnsureAal2::refuse();
        }

        return null;
    }

    private function disabled(): JsonResponse
    {
        return $this->error('Passkeys are disabled.', 'disabled', 404);
    }
}
