<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use SupabaseLaravel\Webhooks\Actions\ReplayDelivery;
use SupabaseLaravel\Webhooks\Http\Requests\ListDeliveriesRequest;
use SupabaseLaravel\Webhooks\Http\Resources\WebhookDeliveryResource;
use SupabaseLaravel\Webhooks\Models\Webhook;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;

/**
 * Delivery history of a webhook and manual replay.
 */
class WebhookDeliveryController extends Controller
{
    public function index(ListDeliveriesRequest $request, Webhook $webhook): AnonymousResourceCollection
    {
        $query = $webhook->deliveries()->orderByDesc('id');

        if ($request->status() !== null) {
            $query->where('status', $request->status());
        }

        if (($from = $request->bound('from')) !== null) {
            $query->where('created_at', '>=', $from);
        }

        if (($to = $request->bound('to')) !== null) {
            $query->where('created_at', '<=', $to);
        }

        return WebhookDeliveryResource::collection($query->paginate($request->perPage()));
    }

    public function show(Webhook $webhook, int $delivery): WebhookDeliveryResource
    {
        return WebhookDeliveryResource::detailed($this->delivery($webhook, $delivery));
    }

    public function replay(Webhook $webhook, int $delivery, ReplayDelivery $action): JsonResponse
    {
        $replay = $action->handle($this->delivery($webhook, $delivery));

        return WebhookDeliveryResource::detailed($replay)->response()->setStatusCode(Response::HTTP_ACCEPTED);
    }

    /**
     * A delivery of THIS webhook only (404 otherwise).
     */
    private function delivery(Webhook $webhook, int $id): WebhookDelivery
    {
        /** @var WebhookDelivery */
        return $webhook->deliveries()->whereKey($id)->firstOrFail();
    }
}
