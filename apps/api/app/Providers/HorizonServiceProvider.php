<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use App\Services\SecondFactorSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

/**
 * Horizon dashboard (`/horizon`, config/horizon.php `path`): administrators
 * only, in every environment. The dashboard is served under the `web`
 * middleware group, so the Angular session cookie (Sanctum stateful SPA)
 * signs the administrator in; nobody else, not even in `local`.
 */
class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Administrators who are not blocked may open Horizon.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', fn (?User $user = null): bool => $user !== null
            && ! $user->isBlocked()
            && $user->hasRole('admin'));
    }

    /**
     * No `local` bypass: the parent lets every visitor in when the
     * environment is local, which is not wanted on a shared dev server.
     */
    protected function authorization(): void
    {
        $this->gate();

        // The second factor of the session too: a session that only knows the
        // password must not read job payloads.
        Horizon::auth(function (Request $request): bool {
            $user = $request->user();

            return $user instanceof User
                && Gate::check('viewHorizon', [$user])
                && ! SecondFactorSession::isPending($request, $user);
        });
    }
}
