<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller as BaseController;
use SupabaseLaravel\Auth\Support\AccountBan;

abstract class Controller extends BaseController
{
    protected function error(string $message, string $code, int $status = 400): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code], $status);
    }

    /**
     * Dedicated refusal of a temporarily banned account (Supabase answers
     * `user_banned` as well).
     */
    protected function banned(Authenticatable $user): JsonResponse
    {
        return response()->json(AccountBan::refusal($user), 403);
    }

    /**
     * Public view of the authenticated user for token clients.
     *
     * @return array<string, mixed>
     */
    protected function userPayload(Authenticatable $user): array
    {
        $payload = ['id' => $user->getAuthIdentifier()];

        foreach (['uuid', 'email', 'first_name', 'last_name', 'email_verified_at'] as $attribute) {
            if (isset($user->{$attribute})) {
                $payload[$attribute] = $user->{$attribute} instanceof \DateTimeInterface
                    ? $user->{$attribute}->format(DATE_ATOM)
                    : $user->{$attribute};
            }
        }

        if (method_exists($user, 'getRoleNames')) {
            $payload['roles'] = $user->getRoleNames()->values()->all();
        }

        return $payload;
    }
}
