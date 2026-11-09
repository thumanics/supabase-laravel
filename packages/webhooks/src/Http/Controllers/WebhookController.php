<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use SupabaseLaravel\Webhooks\Actions\CreateWebhook;
use SupabaseLaravel\Webhooks\Actions\DeleteWebhook;
use SupabaseLaravel\Webhooks\Actions\UpdateWebhook;
use SupabaseLaravel\Webhooks\Http\Requests\WebhookRequest;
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
}
