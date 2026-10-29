<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Facades;

use Illuminate\Support\Facades\Facade;
use SupabaseLaravel\Realtime\RealtimeManager;

/**
 * @method static void publish(string $table, ?list<string> $events = null, ?list<string> $hidden = null)
 * @method static void unpublish(string $table)
 * @method static int forgetUser(int|string $userId)
 * @method static void terminateConnections(int|string $userId)
 * @method static array<string, list<string>> published()
 * @method static array{published: list<string>, missing: list<string>, pruned: list<string>} sync(bool $prune = false)
 * @method static \SupabaseLaravel\Realtime\Publications\PublicationRegistry publications()
 * @method static int drain()
 * @method static void listen(?int $interval = null, ?\Closure $tick = null)
 *
 * @see RealtimeManager
 */
class Realtime extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return RealtimeManager::class;
    }
}
