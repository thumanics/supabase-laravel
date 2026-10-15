<?php

namespace SupabaseLaravel\Auth\Listeners;

use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Services\SessionManager;

/**
 * Revokes the auth_sessions row of a browser whose guard logs out (POST
 * /api/logout, abandoned login, blocked account...). Runs before the
 * application invalidates the Laravel session, while the link is readable.
 */
class EndSessionOnLogout
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly Request $request,
    ) {}

    public function handle(Logout|CurrentDeviceLogout $event): void
    {
        if (! $this->request->hasSession()) {
            return;
        }

        $this->sessions->end($this->request, 'logout');
    }
}
