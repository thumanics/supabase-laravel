<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use SupabaseLaravel\Realtime\Publications\Publication;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Webhooks\Actions\CreateWebhook;
use SupabaseLaravel\Webhooks\Actions\DeleteWebhook;
use SupabaseLaravel\Webhooks\Actions\SendTestDelivery;
use SupabaseLaravel\Webhooks\Actions\UpdateWebhook;
use SupabaseLaravel\Webhooks\Http\Requests\WebhookActionRequest;
use SupabaseLaravel\Webhooks\Http\Requests\WebhookRequest;
use SupabaseLaravel\Webhooks\Http\Resources\WebhookDeliveryResource;
use SupabaseLaravel\Webhooks\Http\Resources\WebhookResource;
use SupabaseLaravel\Webhooks\Models\Webhook;

/**
 * Admin CRUD of the webhooks (the route group is guarded by the
 * `manage-webhooks` Gate; the Form Request checks it again).
 */
class WebhookController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return WebhookResource::collection(Webhook::query()->orderBy('id')->get());
    }

    public function store(WebhookRequest $request, CreateWebhook $action): JsonResponse
    {
        $webhook = $action->handle($request->webhookData(), $request->user());

        return WebhookResource::revealing($webhook)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Webhook $webhook): WebhookResource
    {
        return new WebhookResource($webhook);
    }

    public function update(WebhookRequest $request, Webhook $webhook, UpdateWebhook $action): WebhookResource
    {
        $data = $request->webhookData();
        $webhook = $action->handle($webhook, $data);

        return $data->secret === null ? new WebhookResource($webhook) : WebhookResource::revealing($webhook);
    }

    public function destroy(Webhook $webhook, DeleteWebhook $action): Response
    {
        $action->handle($webhook);

        return response()->noContent();
    }

    /**
     * GET /api/webhooks/tables: the tables a webhook can listen to (those
     * published in config/realtime.php) with the events each one captures.
     */
    public function tables(WebhookActionRequest $request, PublicationRegistry $registry): JsonResponse
    {
        return response()->json(['data' => array_values(array_map(
            static fn (Publication $publication): array => ['table' => $publication->table, 'events' => $publication->events],
            $registry->all(),
        ))]);
    }

    /**
     * POST /api/webhooks/{webhook}/test: sends a sample payload now
     * (throttled on the route: each call is an outgoing request).
     */
    public function test(WebhookActionRequest $request, Webhook $webhook, SendTestDelivery $action): JsonResponse
    {
        return WebhookDeliveryResource::detailed($action->handle($webhook))->response()->setStatusCode(Response::HTTP_ACCEPTED);
    }
}
