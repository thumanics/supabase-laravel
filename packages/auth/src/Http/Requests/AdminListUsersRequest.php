<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use SupabaseLaravel\Auth\Support\ServiceRole;

/**
 * Query of supabase-js `auth.admin.listUsers({ page?, perPage? })`:
 * `?page=1&per_page=50`, plus `filter` (part of the address).
 */
class AdminListUsersRequest extends FormRequest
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
            'page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.self::maxPerPage()],
            'filter' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    public function page(): int
    {
        return $this->filled('page') ? (int) $this->input('page') : 1;
    }

    public function perPage(): int
    {
        return $this->filled('per_page') ? (int) $this->input('per_page') : (int) config('supabase-auth.admin_users.default_per_page', 50);
    }

    public function filter(): ?string
    {
        return $this->filled('filter') ? (string) $this->input('filter') : null;
    }

    public static function maxPerPage(): int
    {
        return max(1, (int) config('supabase-auth.admin_users.max_per_page', 1000));
    }
}
