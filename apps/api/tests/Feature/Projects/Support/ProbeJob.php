<?php

declare(strict_types=1);

namespace Tests\Feature\Projects\Support;

use App\Projects\ProjectContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/**
 * Records what a queued job sees of the project it runs in.
 */
class ProbeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** @var list<array<string, mixed>> */
    public static array $seen = [];

    /** @var list<string> refs seen by failed() */
    public static array $failedIn = [];

    public function __construct(public bool $throws = false) {}

    public function handle(ProjectContext $context): void
    {
        self::$seen[] = [
            'ref' => $context->current()->ref,
            'depth' => $context->depth(),
            'database' => config('database.connections.'.config('database.default').'.database'),
            'cache_prefix' => config('cache.prefix'),
            'cors' => config('cors.allowed_origins'),
            'issuer' => config('supabase-auth.jwt.issuer'),
        ];

        if ($this->throws) {
            throw new RuntimeException('probe failure');
        }
    }

    public function failed(): void
    {
        self::$failedIn[] = app(ProjectContext::class)->current()->ref;
    }
}
