<?php

namespace SupabaseLaravel\Auth\Facades;

use Illuminate\Support\Facades\Facade;
use SupabaseLaravel\Auth\Services\SessionManager;

/**
 * @method static \SupabaseLaravel\Auth\Models\AuthSession start(\Illuminate\Http\Request $request, \Illuminate\Contracts\Auth\Authenticatable $user, array $options = [])
 * @method static \SupabaseLaravel\Auth\Models\AuthSession|null current(\Illuminate\Http\Request $request)
 * @method static \SupabaseLaravel\Auth\Models\AuthSession|null elevateCurrent(\Illuminate\Http\Request $request, string $factor)
 * @method static \SupabaseLaravel\Auth\Models\AuthSession revoke(\SupabaseLaravel\Auth\Models\AuthSession $session, string $reason = 'logout')
 * @method static int revokeAll(\Illuminate\Contracts\Auth\Authenticatable $user, ?string $exceptId = null, string $reason = 'logout_global')
 * @method static \SupabaseLaravel\Auth\Models\AuthSession|null end(\Illuminate\Http\Request $request, string $reason = 'logout')
 *
 * @see SessionManager
 */
class AuthSessions extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return SessionManager::class;
    }
}
