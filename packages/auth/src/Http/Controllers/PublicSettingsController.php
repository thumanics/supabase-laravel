<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\JsonResponse;
use SupabaseLaravel\Auth\Settings\AuthSettings;
use SupabaseLaravel\Auth\Support\Users;

/**
 * GET /auth/v1/settings — what a GoTrue client may know before anybody
 * signs in: which sign-in methods are on, whether sign-ups are open and
 * whether a new address must be confirmed. Never a client id or a secret.
 *
 * GET /auth/v1/health — the service answers.
 */
class PublicSettingsController extends Controller
{
    public function settings(AuthSettings $settings): JsonResponse
    {
        $methods = $settings->signInMethods();

        $external = ['anonymous_users' => $settings->anonymousSignInsEnabled(), 'email' => true, 'phone' => $methods['sms']];
        foreach ($settings->providers() as $provider) {
            $external[$provider['name']] = $provider['enabled'];
        }

        $provider = Users::provider();
        $confirmsEmail = $provider instanceof EloquentUserProvider && $provider->createModel() instanceof MustVerifyEmail;

        return response()->json([
            'external' => $external,
            'disable_signup' => ! $settings->signupEnabled(),
            'mailer_autoconfirm' => ! $confirmsEmail,
            // A number only signs in once a code proved it.
            'phone_autoconfirm' => false,
            'sms_provider' => $methods['sms'] ? $this->smsProvider() : '',
            'saml_enabled' => $methods['sso'],
            'passkeys_enabled' => $methods['passkey'],
            'magic_link_enabled' => (bool) config('supabase-auth.magic_link.enabled', true),
            'captcha_enabled' => (bool) config('supabase-auth.captcha.enabled', false),
        ]);
    }

    /**
     * The name of a built-in driver; a class of the application stays unnamed.
     */
    private function smsProvider(): string
    {
        $driver = (string) config('supabase-auth.sms.driver', 'log');

        return in_array($driver, ['log', 'twilio', 'android_gateway'], true) ? $driver : 'custom';
    }

    public function health(): JsonResponse
    {
        return response()->json([
            'name' => 'GoTrue',
            'version' => 'supabase-laravel',
            'description' => 'GoTrue compatible user registration and authentication API (supabase-laravel/auth)',
        ]);
    }
}
