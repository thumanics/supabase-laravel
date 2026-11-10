<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * The auth settings for the administration: the effective values under
 * `data`, what the screen needs to explain them under `meta` (defaults of
 * the config, keys overridden in the database, providers that can be
 * enabled).
 *
 * @property-read AuthSettings $resource
 */
class AuthSettingsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resource->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function with(Request $request): array
    {
        return [
            'meta' => [
                'defaults' => $this->resource->defaults(),
                'overridden' => array_keys($this->resource->overrides()),
                'available_providers' => $this->resource->availableProviders(),
            ],
        ];
    }
}
