<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use SupabaseLaravel\Auth\Support\ServiceRole;

/**
 * Body of supabase-js `auth.admin.deleteUser(id, shouldSoftDelete?)`.
 */
class AdminDeleteUserRequest extends FormRequest
{
    /**
     * An administrator (the route gate checked the role), or the service
     * the gate admitted (ServiceRole).
     */
    public function authorize(): bool
    {
        return $this->user() !== null || ServiceRole::marked($this);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'should_soft_delete' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    public function soft(): bool
    {
        return $this->boolean('should_soft_delete');
    }
}
