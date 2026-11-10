<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Http\Requests;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Http\FormRequest;
use SupabaseLaravel\Rest\Exceptions\RestException;

/**
 * Every /rest/v1/admin request: a signed-in administrator (a user holding
 * one of `rest.admin_roles`, spatie/laravel-permission `hasAnyRole`) whose
 * account is not blocked. Checked before anything else; anybody else gets
 * 403 in the PostgREST shape (42501, like a table the policy refuses).
 *
 * The blocked check is defence in depth: the routes already carry the
 * application's account gates (`rest.auth_middleware`).
 */
class AdminRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Authenticatable|null $user the package does not know the application's user model */
        $user = $this->user();
        if ($user === null || ! method_exists($user, 'hasAnyRole') || $this->isBlocked($user)) {
            return false;
        }

        $roles = array_values(array_filter((array) config('rest.admin_roles', ['admin']), 'is_string'));

        return $roles !== [] && (bool) $user->hasAnyRole($roles);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    protected function failedAuthorization(): void
    {
        throw new RestException(403, '42501', 'permission denied: administrators only', null, 'The Studio endpoints need one of the roles of rest.admin_roles.');
    }

    private function isBlocked(Authenticatable $user): bool
    {
        if (method_exists($user, 'isBlocked')) {
            return (bool) $user->isBlocked();
        }

        if (method_exists($user, 'getAttribute')) {
            return (bool) $user->getAttribute('is_blocked');
        }

        return false;
    }
}
