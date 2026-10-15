<?php

namespace SupabaseLaravel\Auth\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Services\SessionManager;

/**
 * Opens the auth_sessions row for every browser login handled by a session
 * guard (POST /api/login, "remember me" recall...). The application's login
 * flow is untouched: the row is created from Laravel's Login event, and the
 * session id regeneration that follows keeps the session data, so the link
 * (SessionManager::SESSION_KEY) survives.
 *
 * Every login starts a NEW row at aal1, even on a browser that already had
 * one: the previous row is revoked, so a verified second factor never
 * carries over to the next login.
 */
class StartSessionOnLogin
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly Request $request,
    ) {}

    public function handle(Login $event): void
    {
        if (! $this->request->hasSession() || ! $this->request->session()->isStarted()) {
            return;
        }

        $previous = $this->sessions->resolve($this->request);
        if ($previous !== null) {
            $this->sessions->revoke($previous, 'replaced');
        }

        $this->sessions->forget($this->request);
        $this->sessions->start($this->request, $event->user, [
            'kind' => AuthSession::KIND_BROWSER,
            'idle_minutes' => $this->sessions->idleMinutesFor($event->user, $event->remember),
            'remember' => $event->remember,
        ]);
    }
}
