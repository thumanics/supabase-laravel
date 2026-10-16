<?php

declare(strict_types=1);

namespace Tests\Feature\Rls\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * A queued job that counts the rows of a table, the way a worker would run
 * it: dispatched on the `sync` queue outside any RLS context, so it runs as
 * the connection role and records what it saw.
 */
final class CountRowsJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    /** @var array<string, int> table => rows counted by the last run */
    public static array $counts = [];

    /** @var array<string, string|null> table => RLS role active during the last run */
    public static array $roles = [];

    public function __construct(public readonly string $table) {}

    public function handle(): void
    {
        self::$counts[$this->table] = DB::table($this->table)->count();
        self::$roles[$this->table] = Rls::role();
    }

    public static function reset(): void
    {
        self::$counts = [];
        self::$roles = [];
    }
}
