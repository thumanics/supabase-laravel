<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    /**
     * Registers the channel authorizations.
     *
     * The only authorization endpoint is /api/broadcasting/auth, declared in
     * routes/api.php behind auth:sanctum, user.is.blocked and otp.verified.
     * This provider used to declare a second one, /broadcasting/auth, behind
     * auth:sanctum alone: an account blocked or with a pending second factor
     * could still join its private channels through it.
     *
     * /api/broadcasting/user-auth (Broadcast::userRoutes, same gates) signs
     * the Pusher user authentication: the socket is bound to the account id,
     * which HandleBlockStatusChange uses to terminate its connections.
     * https://pusher.com/docs/channels/using_channels/user-authentication/
     */
    public function boot(): void
    {
        require base_path('routes/channels.php');

        Broadcast::resolveAuthenticatedUserUsing(function (Request $request): ?array {
            $user = $request->user();

            // An unverified account joins no channel (routes/channels.php): no sign-in either.
            if (! $user instanceof User || ! $user->hasVerifiedEmail()) {
                return null;
            }

            // The id only: the client already knows the profile, the socket needs the key.
            return ['id' => (string) $user->getAuthIdentifier()];
        });
    }
}
