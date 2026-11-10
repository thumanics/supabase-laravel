<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use SupabaseLaravel\Auth\Exceptions\InvitationException;
use SupabaseLaravel\Auth\Http\Requests\InviteUserRequest;
use SupabaseLaravel\Auth\Services\InvitationService;

/**
 * POST /auth/v1/admin/invite {email, role?, first_name?, last_name?} —
 * Supabase auth.admin.inviteUserByEmail.
 */
class AdminInviteController extends Controller
{
    public function __construct(private readonly InvitationService $invitations) {}

    public function store(InviteUserRequest $request): JsonResponse
    {
        try {
            $result = $this->invitations->invite(
                (string) $request->input('email'),
                $request->attributesToInvite(),
                $request->user(),
            );
        } catch (InvitationException $e) {
            return $this->error($e->getMessage(), $e->reason, $e->status);
        }

        $user = $result['user'];
        $invitedAt = $user instanceof Model ? $user->getAttribute('invited_at') : null;

        return response()->json([
            'message' => $result['reinvited'] ? 'Invitation sent again.' : 'Invitation sent.',
            'reinvited' => $result['reinvited'],
            'user' => $this->userPayload($user) + [
                'invited_at' => $invitedAt instanceof \DateTimeInterface ? $invitedAt->format(DATE_ATOM) : $invitedAt,
                'invited_by' => $user instanceof Model ? $user->getAttribute('invited_by') : null,
            ],
        ], $result['reinvited'] ? 200 : 201);
    }
}
