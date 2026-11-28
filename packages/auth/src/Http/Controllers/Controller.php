<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller as BaseController;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\UserRepresentation;

abstract class Controller extends BaseController
{
    /**
     * `code` is the code of this project; `errorCode` the GoTrue one, when
     * the table of GoTrueErrors does not already translate `code`.
     */
    protected function error(string $message, string $code, int $status = 400, ?string $errorCode = null): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code] + ($errorCode === null ? [] : ['error_code' => $errorCode]), $status);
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
     * The user as every endpoint answers it: the GoTrue user object plus the
     * keys this project always gave (UserRepresentation).
     *
     * @return array<string, mixed>
     */
    protected function userPayload(Authenticatable $user): array
    {
        return UserRepresentation::of($user);
    }
}
