<?php

namespace App\Http\Resources\Collections;

use App\Http\Resources\AssetAlertResource;
use Illuminate\Http\Resources\Json\ResourceCollection;

class AssetAlertCollection extends ResourceCollection
{
    /**
     * @return array<int|string, mixed>
     */
    public function toArray($request)
    {
        return [
            'message' => __('asset_alerts.list'),
            'data' => AssetAlertResource::collection($this->collection),
        ];
    }

    public function withResponse($request, $response)
    {
        $jsonResponse = json_decode($response->getContent(), true);

        unset(
            $jsonResponse['links'],
            $jsonResponse['data']['links'],
            $jsonResponse['data']['meta']
        );

        $response->setContent(json_encode($jsonResponse));
    }
}
