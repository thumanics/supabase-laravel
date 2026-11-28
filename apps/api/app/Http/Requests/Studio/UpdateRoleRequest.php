<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

/**
 * PATCH /api/studio/roles/{role} {login?, createdb?, createrole?, connection_limit?, valid_until?, password?}
 *
 * At least one attribute; the name is the one of the route.
 */
class UpdateRoleRequest extends StoreRoleRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->attributeRules(),
            'any' => ['required_without_all:login,createdb,createrole,connection_limit,valid_until,password'],
        ];
    }
}
