<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * PUT /auth/v1/admin/settings: a partial update, only the keys sent are
 * stored. Bounds follow the Supabase dashboard
 * (https://supabase.com/docs/guides/auth/general-configuration,
 * https://supabase.com/docs/guides/auth/sessions): a password of 8
 * characters at least, an access token between one minute and one day.
 */
class UpdateAuthSettingsRequest extends AuthSettingsRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            AuthSettings::SIGNUP_ENABLED => ['sometimes', 'boolean'],
            AuthSettings::PASSWORD_MIN_LENGTH => ['sometimes', 'integer', 'min:8', 'max:128'],
            AuthSettings::MFA_REQUIRED_FOR_ADMINS => ['sometimes', 'boolean'],
            AuthSettings::SESSION_IDLE_MINUTES => ['sometimes', 'integer', 'min:5', 'max:525600'],
            AuthSettings::SESSION_MAX_MINUTES => ['sometimes', 'nullable', 'integer', 'min:5', 'max:525600'],
            AuthSettings::JWT_TTL_SECONDS => ['sometimes', 'integer', 'min:60', 'max:86400'],
            AuthSettings::REFRESH_TTL_MINUTES => ['sometimes', 'integer', 'min:5', 'max:525600'],
            AuthSettings::EXTERNAL_PROVIDERS => ['sometimes', 'array', 'max:20'],
            AuthSettings::EXTERNAL_PROVIDERS.'.*' => ['string', 'distinct', Rule::in(app(AuthSettings::class)->availableProviders())],
        ];
    }

    /**
     * The maximum lifetime of a session cannot be shorter than its idle
     * timeout (compared with the current value when only one is sent).
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny([AuthSettings::SESSION_IDLE_MINUTES, AuthSettings::SESSION_MAX_MINUTES])) {
                    return;
                }

                $current = app(AuthSettings::class)->all();
                $idle = $this->input(AuthSettings::SESSION_IDLE_MINUTES, $current[AuthSettings::SESSION_IDLE_MINUTES]);
                $max = $this->exists(AuthSettings::SESSION_MAX_MINUTES)
                    ? $this->input(AuthSettings::SESSION_MAX_MINUTES)
                    : $current[AuthSettings::SESSION_MAX_MINUTES];

                if ($max !== null && (int) $max < (int) $idle) {
                    $validator->errors()->add(
                        AuthSettings::SESSION_MAX_MINUTES,
                        'The maximum lifetime of a session must not be shorter than its idle timeout.',
                    );
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            AuthSettings::EXTERNAL_PROVIDERS.'.*.in' => 'The provider :input has no credentials in config/services.php.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return array_intersect_key($validated, AuthSettings::CONFIG_KEYS);
    }
}
