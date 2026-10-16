<?php

declare(strict_types=1);

namespace App\Providers;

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
     */
    public function boot(): void
    {
        require base_path('routes/channels.php');
    }
}
