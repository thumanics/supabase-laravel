<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The state DescribeVector::status() reports (extension, provider, tables).
 */
class VectorStatusResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $status */
        $status = $this->resource;

        return $status;
    }
}
