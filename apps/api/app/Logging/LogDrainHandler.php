<?php

declare(strict_types=1);

namespace App\Logging;

use App\Services\Studio\LogDrains\LogDrainBuffer;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/**
 * Monolog handler of the `log_drain` channel (config/logging.php, part of the
 * default stack). It never sends anything: it hands the record to
 * LogDrainBuffer, which stores it for the scheduled `logs:drain` command when
 * an enabled drain wants it, and which swallows every failure.
 */
class LogDrainHandler extends AbstractProcessingHandler
{
    public function __construct(int|string|Level $level = Level::Debug, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
    }

    public function handle(LogRecord $record): bool
    {
        try {
            if ($record->level->value >= $this->level->value) {
                $this->write($record);
            }
        } catch (Throwable) {
            // Logging must never throw.
        }

        return false;
    }

    protected function write(LogRecord $record): void
    {
        $context = $record->context;

        if ($record->extra !== []) {
            $context['extra'] = $record->extra;
        }

        $context['channel'] = $record->channel;

        LogDrainBuffer::push('application', $record->level->value, $record->message, $context, $record->datetime);
    }
}
