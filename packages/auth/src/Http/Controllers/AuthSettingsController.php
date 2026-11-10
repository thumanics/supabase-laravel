<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Controllers;

use SupabaseLaravel\Auth\Actions\UpdateAuthSettings;
use SupabaseLaravel\Auth\Http\Requests\AuthSettingsRequest;
use SupabaseLaravel\Auth\Http\Requests\UpdateAuthSettingsRequest;
use SupabaseLaravel\Auth\Http\Resources\AuthSettingsResource;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * GET / PUT /auth/v1/admin/settings — the "General configuration" page of
 * the Supabase dashboard (https://supabase.com/docs/guides/auth/general-configuration):
 * sign-ups, password length, MFA for administrators, session and token
 * lifetimes, enabled providers. Administrators only.
 */
class AuthSettingsController extends Controller
{
    public function show(AuthSettingsRequest $request, AuthSettings $settings): AuthSettingsResource
    {
        return new AuthSettingsResource($settings);
    }

    public function update(UpdateAuthSettingsRequest $request, UpdateAuthSettings $action, AuthSettings $settings): AuthSettingsResource
    {
        $sessionId = $request->attributes->get(SessionManager::ATTRIBUTE_SESSION_ID);

        $action->handle($request->settings(), $request->user(), is_string($sessionId) ? $sessionId : null, $request->resetKeys());

        return new AuthSettingsResource($settings);
    }
}
