<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\AuthHooks\AuthHookListeners;
use App\Services\AuthHooks\AuthHooks;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use SupabaseLaravel\Auth\Events\CreatingUser;
use SupabaseLaravel\Auth\Events\CustomizingAccessToken;
use SupabaseLaravel\Auth\Events\SessionStarted;

/**
 * Auth hooks (Studio > Hooks d'authentification): plugs the hook points
 * into the events of packages/auth and the mailer. The text messages go
 * through HookedSmsSender, bound by LogDrainServiceProvider with the SMS log.
 */
class AuthHooksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AuthHooks::class);
    }

    public function boot(): void
    {
        Event::listen(CreatingUser::class, [AuthHookListeners::class, 'creatingUser']);
        Event::listen(CustomizingAccessToken::class, [AuthHookListeners::class, 'customizingAccessToken']);
        Event::listen(SessionStarted::class, [AuthHookListeners::class, 'sessionStarted']);
        Event::listen(MessageSending::class, [AuthHookListeners::class, 'messageSending']);
    }
}
