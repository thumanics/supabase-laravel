<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Exceptions\MfaException;
use SupabaseLaravel\Auth\Http\Middleware\EnsureAal2;
use SupabaseLaravel\Auth\Http\Requests\EnrollFactorRequest;
use SupabaseLaravel\Auth\Http\Requests\VerifyFactorRequest;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\MfaChallenge;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Services\TokenService;

/**
 * MFA factors (Supabase: /auth/v1/factors). Verification is open at aal1
 * (that is how a session reaches aal2); so is the enrollment of the FIRST
 * factor, while an account already gated needs aal2 to add one (store()),
 * as it does to unenroll one (route middleware).
 */
class FactorController extends Controller
{
    public function __construct(
        private readonly MfaService $mfa,
        private readonly TokenService $tokens,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $factors = $this->mfa->factorsOf($user)->map->toPublic()->values()->all();

        // The legacy e-mail second factor of the application (users.otp_enabled)
        // is reported as a factor so clients see the whole picture.
        if (method_exists($user, 'getOtpEnabledAttribute') && $user->getOtpEnabledAttribute()) {
            $factors[] = [
                'id' => 'email',
                'type' => MfaFactor::TYPE_EMAIL,
                'status' => MfaFactor::STATUS_VERIFIED,
                'friendly_name' => 'E-mail (account setting)',
                'last_used_at' => null,
                'created_at' => null,
            ];
        }

        return response()->json([
            'factors' => $factors,
            'aal' => $request->attributes->get('auth.aal'),
            'recovery_codes_remaining' => $this->mfa->remainingRecoveryCodes($user),
        ]);
    }

    public function store(EnrollFactorRequest $request): JsonResponse
    {
        $user = $request->user();
        $name = $request->input('friendly_name');

        // An account that already requires a second factor only adds one
        // from an aal2 session: otherwise a password alone would enrol a new
        // authenticator and verify it (verifying a fresh factor elevates the
        // session), bypassing the existing one. Supabase (GoTrue
        // internal/api/mfa.go EnrollFactor): "AAL2 required to enroll a new
        // factor" (insufficient_aal) when a verified factor exists.
        if ($request->attributes->get('auth.mfa_required') === true
            && $request->attributes->get(SessionManager::ATTRIBUTE_AAL) !== AuthSession::AAL2) {
            return EnsureAal2::refuse();
        }

        try {
            return match ($request->input('factor_type')) {
                MfaFactor::TYPE_TOTP => $this->enrolledTotp($this->mfa->enrollTotp($user, $name)),
                MfaFactor::TYPE_EMAIL => response()->json($this->mfa->enrollEmail($user, $name)->toPublic(), 201),
                default => response()->json($this->mfa->enrollWebAuthn($user, $name), 201),
            };
        } catch (MfaException $e) {
            return $this->error($e->getMessage(), $e->reason, $e->status);
        }
    }

    public function challenge(Request $request, string $factor): JsonResponse
    {
        $model = $this->factorOf($request, $factor);
        if ($model === null) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        $user = $request->user();

        try {
            // Asked first: without it the challenge could not be answered.
            $webauthn = $model->type === MfaFactor::TYPE_WEBAUTHN && $user !== null ? $this->mfa->webAuthnChallenge($user) : null;
        } catch (MfaException $e) {
            return $this->error($e->getMessage(), $e->reason, $e->status);
        }

        $challenge = $this->mfa->challenge($model, $request);

        return response()->json([
            'id' => $challenge->id,
            'type' => $model->type,
            'expires_at' => $challenge->expires_at->getTimestamp(),
        ] + ($webauthn === null ? [] : ['webauthn' => ['type' => 'get', 'options' => $webauthn]]), 201);
    }

    public function verify(VerifyFactorRequest $request, string $factor): JsonResponse
    {
        $model = $this->factorOf($request, $factor);
        if ($model === null) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        // Completing the enrollment of a passkey needs no secret only the
        // person who started it knows (a TOTP code needs the secret shown
        // once): on an account that requires a second factor it is held to
        // the rule of store(), or a password alone would finish it with an
        // authenticator of its own.
        if ($model->type === MfaFactor::TYPE_WEBAUTHN && ! $model->isVerified()
            && $request->attributes->get('auth.mfa_required') === true
            && $request->attributes->get(SessionManager::ATTRIBUTE_AAL) !== AuthSession::AAL2) {
            return EnsureAal2::refuse();
        }

        $challenge = $request->filled('challenge_id')
            ? MfaChallenge::query()->whereKey($request->input('challenge_id'))->first()
            : null;

        if ($request->filled('challenge_id') && $challenge === null) {
            return $this->error('Unknown challenge.', 'invalid_challenge', 422);
        }

        try {
            $session = $this->mfa->verify($model, $challenge, (string) $request->input('code'), $request);
        } catch (MfaException $e) {
            return $this->error($e->getMessage(), $e->reason, $e->status);
        }

        return $this->elevated($request, $session, $model);
    }

    public function destroy(Request $request, string $factor): JsonResponse
    {
        $model = $this->factorOf($request, $factor);
        if ($model === null) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        $this->mfa->unenroll($model);

        return response()->json(['message' => 'Factor removed.', 'id' => $model->id]);
    }

    /**
     * Response of a successful verification: a token session gets fresh
     * tokens carrying aal2 (Supabase semantics), a browser only the level.
     */
    private function elevated(Request $request, ?AuthSession $session, MfaFactor $factor): JsonResponse
    {
        $payload = [
            'message' => 'Factor verified.',
            'factor_id' => $factor->id,
            'aal' => $session?->aal ?? AuthSession::AAL1,
            'session_id' => $session?->id,
        ];

        if ($session !== null && $session->kind === AuthSession::KIND_TOKEN) {
            $payload += $this->tokens->issue($session, $request->user());
        }

        return response()->json($payload);
    }

    private function enrolledTotp(array $enrollment): JsonResponse
    {
        /** @var MfaFactor $factor */
        $factor = $enrollment['factor'];

        return response()->json([
            'id' => $factor->id,
            'type' => $factor->type,
            'status' => $factor->status,
            'friendly_name' => $factor->friendly_name,
            'totp' => [
                'secret' => $enrollment['secret'],
                'uri' => $enrollment['uri'],
                // Render the URI as a QR code on the client (no image library
                // is shipped with the package).
                'qr_code' => null,
            ],
        ], 201);
    }

    private function factorOf(Request $request, string $id): ?MfaFactor
    {
        return MfaFactor::query()
            ->whereKey($id)
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->first();
    }
}
