<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Services\SessionManager;

class UserController extends Controller
{
    public function __invoke(Request $request, SessionManager $sessions, MfaService $mfa): JsonResponse
    {
        $session = $sessions->current($request);
        $user = $request->user();

        return response()->json([
            'user' => $this->userPayload($user),
            'session_id' => $session?->id,
            'aal' => $request->attributes->get(SessionManager::ATTRIBUTE_AAL),
            'mfa_required' => (bool) $request->attributes->get('auth.mfa_required', false),
            'factors' => $mfa->factorsOf($user)->map->toPublic()->values(),
        ]);
    }
}
