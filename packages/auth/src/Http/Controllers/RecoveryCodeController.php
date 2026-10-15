<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Exceptions\MfaException;
use SupabaseLaravel\Auth\Http\Requests\RecoveryCodeRequest;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Services\TokenService;

class RecoveryCodeController extends Controller
{
    public function __construct(
        private readonly MfaService $mfa,
        private readonly TokenService $tokens,
    ) {}

    /**
     * (Re)generate the codes: aal2 and a recent authentication are required
     * by the route.
     */
    public function store(Request $request): JsonResponse
    {
        return response()->json([
            'codes' => $this->mfa->generateRecoveryCodes($request->user()),
        ], 201);
    }

    public function verify(RecoveryCodeRequest $request): JsonResponse
    {
        try {
            $session = $this->mfa->useRecoveryCode($request->user(), (string) $request->input('code'), $request);
        } catch (MfaException $e) {
            return $this->error($e->getMessage(), $e->reason, $e->status);
        }

        $payload = [
            'message' => 'Recovery code accepted.',
            'aal' => $session?->aal ?? AuthSession::AAL1,
            'recovery_codes_remaining' => $this->mfa->remainingRecoveryCodes($request->user()),
        ];

        if ($session !== null && $session->kind === AuthSession::KIND_TOKEN) {
            $payload += $this->tokens->issue($session, $request->user());
        }

        return response()->json($payload);
    }
}
