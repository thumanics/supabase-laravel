<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * GET /auth/v1/admin/settings: administrators only (`supabase-auth.admin_roles`),
 * not blocked, and never through a session still waiting for its second
 * factor.
 */
class AuthSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! app(AuthSettings::class)->isAdmin($user)) {
            return false;
        }

        if ((bool) ($user->is_blocked ?? false)) {
            return false;
        }

        return $this->attributes->get('auth.mfa_required') !== true
            || $this->attributes->get(SessionManager::ATTRIBUTE_AAL) === AuthSession::AAL2;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
