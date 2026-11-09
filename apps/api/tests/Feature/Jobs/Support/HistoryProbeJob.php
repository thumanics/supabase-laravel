<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use RuntimeException;

/**
 * A plain queued job of the job-history tests: succeeds, or throws when
 * asked to, so the recorder sees a JobProcessed or a JobFailed.
 */
final class HistoryProbeJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 2;

    public int $timeout = 45;

    public function __construct(public readonly bool $fail = false) {}

    public function handle(): void
    {
        if ($this->fail) {
            throw new RuntimeException('probe failure');
        }
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['probe', $this->fail ? 'failing' : 'passing'];
    }
}
