<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs\Support;

use App\Traits\Trackable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * A Trackable job (App\Traits\Trackable, the progress row created before
 * dispatch): the history must reuse that row instead of opening a second one.
 */
final class TrackedProbeJob implements ShouldQueue
{
    use Dispatchable, Queueable, Trackable;

    public function __construct(public readonly int $steps = 3)
    {
        $this->prepareStatus();
        $this->setInput(['steps' => $steps]);
    }

    public function handle(): void
    {
        $this->setProgressMax($this->steps);

        for ($step = 1; $step <= $this->steps; $step++) {
            $this->setProgressNow($step);
        }

        $this->setOutput(['done' => $this->steps]);
    }
}
