<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use SupabaseLaravel\Realtime\Broadcasts\BroadcastStore;
use SupabaseLaravel\Realtime\Http\Requests\AdminRequest;
use SupabaseLaravel\Realtime\Outbox\OutboxRepository;

/**
 * GET /realtime/v1/admin/outbox/stats: pending, failed and published
 * changes, and why the last failures failed. Never a captured row.
 * `broadcasts`: the messages sent with realtime.send() kept for the replay
 * (counters and retention, never a payload).
 */
class AdminOutboxController extends Controller
{
    public function __invoke(AdminRequest $request, OutboxRepository $outbox, BroadcastStore $broadcasts): JsonResponse
    {
        return new JsonResponse(['data' => [...$outbox->stats(), 'failures' => $outbox->failures(), 'broadcasts' => $broadcasts->stats()]]);
    }
}
