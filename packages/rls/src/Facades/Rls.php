<?php

namespace SupabaseLaravel\Rls\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Rls\Schema\RlsSchema;

/**
 * @method static mixed asUser(\Illuminate\Contracts\Auth\Authenticatable $user, Closure $callback, ?\Illuminate\Http\Request $request = null)
 * @method static mixed asAnonymous(Closure $callback, ?\Illuminate\Http\Request $request = null)
 * @method static mixed asService(Closure $callback)
 * @method static mixed as(string $role, array<string, mixed> $claims, Closure $callback, ?Closure $shouldRollback = null, array<string, string> $settings = [])
 * @method static array<string, string> roleSettings(string $key)
 * @method static string|null currentSetting(string $name)
 * @method static \SupabaseLaravel\Rls\RlsContext|null current()
 * @method static string|null role()
 * @method static array<string, mixed>|null claims()
 * @method static bool active()
 * @method static bool isActive()
 * @method static bool isPostgres()
 * @method static string roleName(string $key)
 * @method static \Illuminate\Database\ConnectionInterface connection()
 * @method static void enable(string $table, bool $force = false)
 * @method static void disable(string $table)
 * @method static \SupabaseLaravel\Rls\Schema\PolicyBuilder policy(string $table, ?string $name = null)
 * @method static void dropPolicy(string $table, string $name)
 * @method static void expose(string $table, string|list<string>|null $roles = null, array<int|string, string|list<string>> $privileges = ['select', 'insert', 'update', 'delete'])
 * @method static void revoke(string $table, string|list<string>|null $roles = null, ?list<string> $privileges = null)
 * @method static array<string, list<string>> syncGrants(bool $prune = false)
 * @method static void assertConnectionRoleKeepsEveryRow(list<string> $tables, string $reason)
 *
 * @see RlsManager
 * @see RlsSchema
 */
class Rls extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return RlsManager::class;
    }
}
