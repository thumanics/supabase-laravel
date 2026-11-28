<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use SupabaseLaravel\Auth\Exceptions\AdminUserException;
use SupabaseLaravel\Auth\Http\Requests\GenerateLinkRequest;
use SupabaseLaravel\Auth\Services\AdminLinkService;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Support\UserRepresentation;

/**
 * POST /auth/v1/admin/generate_link {type, email, password?, new_email?,
 * data?, redirect_to?} — supabase-js `auth.admin.generateLink`. Answered as
 * GoTrue does: the user object with, at its top level, `action_link`,
 * `email_otp`, `hashed_token`, `verification_type` and `redirect_to`
 * (supabase-js splits them into `properties` and `user`). No e-mail leaves.
 */
class AdminGenerateLinkController extends Controller
{
    public function __construct(
        private readonly AdminLinkService $links,
        private readonly MfaService $mfa,
    ) {}

    public function store(GenerateLinkRequest $request): JsonResponse
    {
        try {
            $link = $this->links->generate((string) $request->input('type'), $request->linkInput(), $request->user());
        } catch (AdminUserException $e) {
            return $this->error($e->getMessage(), $e->reason, $e->status, $e->reason);
        }

        return response()->json(UserRepresentation::withFactors($link['user'], $this->mfa->factorsOf($link['user'])) + [
            'action_link' => $link['action_link'],
            'email_otp' => $link['token'],
            'hashed_token' => $link['token'],
            'verification_type' => $link['verification_type'],
            'redirect_to' => $link['redirect_to'],
        ]);
    }
}
