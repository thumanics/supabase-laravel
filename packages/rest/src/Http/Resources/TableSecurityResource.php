<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use SupabaseLaravel\Rest\Schema\TablePolicy;
use SupabaseLaravel\Rest\Schema\TableSecurity;

/**
 * @mixin TableSecurity
 */
class TableSecurityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var TableSecurity $security */
        $security = $this->resource;

        return [
            'name' => $security->name,
            'table' => $security->table,
            'rls_enabled' => $security->enabled,
            'rls_forced' => $security->forced,
            'policies' => array_map(fn (TablePolicy $policy): array => [
                'name' => $policy->name,
                'command' => $policy->command,
                'permissive' => $policy->permissive,
                'roles' => $policy->roles,
                'using' => $policy->using,
                'check' => $policy->check,
            ], $security->policies),
        ];
    }
}
