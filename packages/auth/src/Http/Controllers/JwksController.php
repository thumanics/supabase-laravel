<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use SupabaseLaravel\Auth\Services\KeyManager;

class JwksController extends Controller
{
    public function __invoke(KeyManager $keys): JsonResponse
    {
        return response()->json($keys->jwks())
            ->header('Cache-Control', 'public, max-age=600');
    }
}
