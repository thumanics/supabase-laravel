<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Services\Studio\LogDrains\DestinationGuard;
use App\Services\Studio\LogDrains\UnsafeDestination;
use App\Services\Studio\PlatformSettings;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PUT /api/studio/platform-settings: `settings` {key: value}, `reset` [key],
 * `clear` [secret key]. Every rule comes from the registry; a key that is
 * not in it is refused.
 */
class PlatformSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $keys = array_keys(PlatformSettings::registry());

        $rules = [
            'settings' => ['sometimes', 'array'],
            'reset' => ['sometimes', 'array'],
            'reset.*' => ['string', Rule::in($keys)],
            'clear' => ['sometimes', 'array'],
            'clear.*' => ['string', Rule::in(PlatformSettings::secretKeys())],
        ];

        foreach ($keys as $key) {
            $rules['settings.'.$key] = PlatformSettings::rulesFor($key);
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $unknown = array_diff(array_keys((array) $this->input('settings', [])), array_keys(PlatformSettings::registry()));

            foreach ($unknown as $key) {
                $validator->errors()->add('settings.'.$key, 'Unknown setting.');
            }

            if ((array) $this->input('settings', []) === [] && (array) $this->input('reset', []) === [] && (array) $this->input('clear', []) === []) {
                $validator->errors()->add('settings', 'Nothing to change.');
            }

            $this->checkDestinations($validator);
        });
    }

    /**
     * URL settings get the checks of the log drains (no metadata / link-local
     * address, private networks per config, no credentials in the URL), and a
     * new SMS gateway address requires its password again, so that the
     * stored one is never sent to a host it was not typed for.
     */
    private function checkDestinations(Validator $validator): void
    {
        $settings = (array) $this->input('settings', []);
        $registry = PlatformSettings::registry();

        foreach ($settings as $key => $value) {
            if (! isset($registry[$key]) || $registry[$key]['type'] !== 'url' || ! is_string($value) || trim($value) === '') {
                continue;
            }

            try {
                app(DestinationGuard::class)->check(trim($value));
            } catch (UnsafeDestination $e) {
                $validator->errors()->add('settings.'.$key, __('studio.log_drain_url_'.$e->reason));
            }
        }

        $newUrl = $settings['sms_gateway_url'] ?? null;
        $current = (string) config('supabase-auth.sms.android_gateway.url', '');
        $password = $settings['sms_gateway_password'] ?? null;
        // Typed again means a new value that is actually stored: not one that
        // the same request resets to the .env value or clears.
        $untouched = array_merge((array) $this->input('reset', []), (array) $this->input('clear', []));
        $typed = is_string($password) && trim($password) !== '' && ! in_array('sms_gateway_password', $untouched, true);

        if (is_string($newUrl) && rtrim(trim($newUrl), '/') !== rtrim($current, '/')
            && (string) config('supabase-auth.sms.android_gateway.password', '') !== ''
            && ! $typed) {
            $validator->errors()->add('settings.sms_gateway_password', __('studio.platform_settings_secret_again'));
        }
    }
}
