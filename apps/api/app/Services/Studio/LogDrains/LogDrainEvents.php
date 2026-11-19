<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains;

use Illuminate\Support\Carbon;

/**
 * The exported shape of a buffered row.
 */
final class LogDrainEvents
{
    /**
     * @return array{id: int, timestamp: string, timestamp_ns: string, source: string, level: string, level_value: int, message: string, context: array<array-key, mixed>, app: string, env: string}
     */
    public static function fromRow(object $row): array
    {
        $at = Carbon::parse((string) $row->logged_at, 'UTC');
        $context = json_decode((string) $row->context, true);

        return [
            'id' => (int) $row->id,
            'timestamp' => $at->format('Y-m-d\TH:i:s.v\Z'),
            'timestamp_ns' => $at->format('U').$at->format('u').'000',
            'source' => (string) $row->source,
            'level' => LogDrainBuffer::levelName((int) $row->level),
            'level_value' => (int) $row->level,
            'message' => (string) $row->message,
            'context' => is_array($context) ? $context : [],
            'app' => (string) config('app.name'),
            'env' => (string) config('app.env'),
        ];
    }

    /**
     * A synthetic event for "send a test event".
     *
     * @return array{id: int, timestamp: string, timestamp_ns: string, source: string, level: string, level_value: int, message: string, context: array<array-key, mixed>, app: string, env: string}
     */
    public static function test(string $source = 'application', string $level = 'error'): array
    {
        $at = Carbon::now('UTC');

        return [
            'id' => 0,
            'timestamp' => $at->format('Y-m-d\TH:i:s.v\Z'),
            'timestamp_ns' => $at->format('U').$at->format('u').'000',
            'source' => $source,
            'level' => $level,
            'level_value' => LogDrainBuffer::levelValue($level),
            'message' => 'Test event sent from Studio > Log drains',
            'context' => ['test' => true],
            'app' => (string) config('app.name'),
            'env' => (string) config('app.env'),
        ];
    }
}
