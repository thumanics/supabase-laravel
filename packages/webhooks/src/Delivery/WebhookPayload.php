<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Delivery;

use SupabaseLaravel\Realtime\Outbox\OutboxEntry;

/**
 * The body of a delivery, in the shape of a Supabase database webhook
 * (https://supabase.com/docs/guides/database/webhooks#payload):
 *
 *   {"type": "INSERT"|"UPDATE"|"DELETE", "table": "...", "schema": "public",
 *    "record": {...}|null, "old_record": {...}|null}
 *
 * `record` is the new row as the capture trigger stored it (minus the
 * `hidden` columns of the publication, which never reach the outbox);
 * `old_record` is the primary key of the old row, or the full old row when
 * the table has `REPLICA IDENTITY FULL`, like Supabase. A webhook is a
 * server-to-server integration configured by an administrator, so the row
 * is not filtered by the column privileges of the `authenticated` role as
 * the realtime broadcast is.
 */
final class WebhookPayload
{
    /**
     * @return array{type: string, table: string, schema: string, record: array<string, mixed>|null, old_record: array<string, mixed>|null}
     */
    public static function fromEntry(OutboxEntry $entry): array
    {
        return [
            'type' => $entry->operation,
            'table' => $entry->table,
            'schema' => $entry->schema,
            'record' => $entry->record,
            'old_record' => $entry->oldRecord,
        ];
    }

    /**
     * The exact bytes that are sent and signed.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function encode(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
