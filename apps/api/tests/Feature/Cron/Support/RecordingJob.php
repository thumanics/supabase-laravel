<?php

declare(strict_types=1);

namespace Tests\Feature\Cron\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Job class the cron tests put in `cron.allowed_jobs`: built by the
 * container from the row's `arguments`, it records what it was run with.
 */
final class RecordingJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    /** @var list<array{0: string, 1: int}> */
    public static array $runs = [];

    public function __construct(public readonly string $label = 'default', public readonly int $count = 1) {}

    public function handle(): void
    {
        self::$runs[] = [$this->label, $this->count];
    }
}
