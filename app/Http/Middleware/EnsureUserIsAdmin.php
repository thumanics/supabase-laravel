<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next, ...$requiredRoles): Response
{
    // Si aucun rôle n'a été fourni, définir un rôle par défaut
    if (empty($requiredRoles)) {
        $requiredRoles = ['admin'];
    }

    // Si l'utilisateur est authentifié
    if (Auth::check()) {
        $user = Auth::user();

        // Vérification multiple
        if (! $user->hasAnyRole($requiredRoles)) {
            Auth::logout();
            return response()->json([
                'message' => __('maintenance.unauthorized_user'),
            ], 403);
        }

        return $next($request);
    }

    // Avant authentification → vérifier par email
    $email = $request->input('email');
    if ($email) {
        $user = User::where('email', $email)->first();

        if ($user && ! $user->hasAnyRole($requiredRoles)) {
            return response()->json([
                'message' => __('maintenance.unauthorized_user'),
            ], 403);
        }
    }

    return $next($request);
}

}