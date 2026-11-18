<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Sync\Push\PushPayload;
use SupabaseLaravel\Sync\Push\PushService;

/**
 * `POST /sync/v1/push`: a batch of mutations of existing rows. See
 * PushService for the answer. The batch is checked whole (size, shape, names)
 * before the first mutation is looked at; the answer is 200 with one outcome
 * per mutation, a 4xx / 5xx means that nothing of the batch was kept.
 */
class PushController
{
    public function __construct(
        private readonly PushPayload $payload,
        private readonly PushService $push,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $batch = $this->payload->parse($request);

        return new JsonResponse([...$this->push->push($request, $batch['user'], $batch['mutations']), 'server_time' => now()->toIso8601String()], 200, ['Cache-Control' => 'no-store, private']);
    }
}
