<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\LogDrain;
use App\Services\Studio\LogDrains\LogDrainBuffer;
use App\Services\Studio\LogDrains\LogDrainDelivery;
use Illuminate\Console\Command;
use Throwable;

/**
 * Ships the buffered log events (table log_drain_events) to every enabled
 * drain of Studio > Log drains, at most studio.log_drains.batch_size events
 * per drain and per run, then trims the buffer to studio.log_drains.buffer_max
 * and purges what every enabled drain has shipped. Scheduled every minute
 * (routes/console.php). A failing drain waits for its backoff; the other
 * drains are not held back.
 */
class DrainLogs extends Command
{
    protected $signature = 'logs:drain {--drain= : Only the drain with this id} {--force : Ignore the backoff}';

    protected $description = 'Ship the buffered logs to the enabled log drains and purge what was delivered';

    public function handle(LogDrainDelivery $delivery): int
    {
        if (! config('studio.log_drains.enabled', true) || ! LogDrainBuffer::connection()->getSchemaBuilder()->hasTable('log_drains') || ! LogDrainBuffer::connection()->getSchemaBuilder()->hasTable('log_drain_events')) {
            return self::SUCCESS;
        }

        $query = LogDrain::query()->where('enabled', true)->orderBy('id');

        if ($this->option('drain') !== null) {
            $query->whereKey((int) $this->option('drain'));
        }

        foreach ($query->get() as $drain) {
            $result = $delivery->deliver($drain, (bool) $this->option('force'));

            $this->line("#{$drain->id} {$drain->name}: {$result['status']}".($result['events'] > 0 ? " ({$result['events']})" : '').($result['error'] !== null ? " {$result['error']}" : ''));
        }

        try {
            $maintenance = LogDrainBuffer::suspended(static fn (): array => LogDrainBuffer::maintain());
            $this->line("buffer: {$maintenance['trimmed']} dropped over the cap, {$maintenance['purged']} purged");
        } catch (Throwable) {
            $this->line('buffer: maintenance failed');
        }

        return self::SUCCESS;
    }
}
