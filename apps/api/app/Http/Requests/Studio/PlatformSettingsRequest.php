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

            $this->checkReserved($validator);
            $this->checkDestinations($validator);
        });
    }

    /**
     * A hosted project does not change the settings reserved to the
     * installation (PlatformSettings::RESERVED), nor resets or clears them.
     */
    private function checkReserved(Validator $validator): void
    {
        $settings = (array) $this->input('settings', []);

        foreach (app(PlatformSettings::class)->reservedKeys() as $key) {
            if (array_key_exists($key, $settings)) {
                $validator->errors()->add('settings.'.$key, __('studio.platform_settings_reserved'));
            }

            foreach (['reset', 'clear'] as $list) {
                if (in_array($key, (array) $this->input($list, []), true)) {
                    $validator->errors()->add($list, __('studio.platform_settings_reserved'));
                }
            }
        }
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

        if ($this->restoresSecretElsewhere('sms_gateway_password', ['sms_gateway_url'], $settings)) {
            $validator->errors()->add('settings.sms_gateway_password', __('studio.platform_settings_secret_again'));
        }

        $this->checkAiProvider($validator, $settings);
    }

    /**
     * Would this request give a secret its .env value back (a reset) while
     * one of the settings that say where it is sent stays away from its own
     * .env value? The secret of the .env would then go to a host it was not
     * written for, whatever was typed in an earlier request.
     *
     * @param  list<string>  $destinations
     * @param  array<array-key, mixed>  $settings
     */
    private function restoresSecretElsewhere(string $secret, array $destinations, array $settings): bool
    {
        return in_array($secret, (array) $this->input('reset', []), true)
            && app(PlatformSettings::class)->default($secret) !== null
            && ! $this->atDefaults($destinations, $settings);
    }

    /**
     * Do these settings have their .env value once the request is applied?
     * A reset wins over a submitted value, as in PlatformSettings::update().
     *
     * @param  list<string>  $keys
     * @param  array<array-key, mixed>  $settings
     */
    private function atDefaults(array $keys, array $settings): bool
    {
        $platform = app(PlatformSettings::class);
        $reset = (array) $this->input('reset', []);
        $plain = static fn (mixed $value): string => rtrim(trim(is_scalar($value) ? (string) $value : ''), '/');

        foreach ($keys as $key) {
            if (in_array($key, $reset, true)) {
                continue;
            }

            $after = array_key_exists($key, $settings) ? $settings[$key] : $platform->effective($key);

            if ($plain($after) !== $plain($platform->default($key))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The API key of the AI assistant is sent to its base URL: a new address
     * or driver (typed, or a reset to the .env value) requires the key again,
     * or its removal, so that the stored one never goes to a host it was not
     * typed for. A reset of the key gives the .env one back: the address and
     * the driver must then be the .env ones as well.
     *
     * @param  array<array-key, mixed>  $settings
     */
    private function checkAiProvider(Validator $validator, array $settings): void
    {
        $reset = (array) $this->input('reset', []);

        if ($this->restoresSecretElsewhere('ai_api_key', ['ai_base_url', 'ai_driver'], $settings)) {
            $validator->errors()->add('settings.ai_api_key', __('studio.platform_settings_secret_again'));

            return;
        }

        if ((string) config('studio.ai.api_key', '') === '') {
            return;
        }

        // The key, the address and the driver all go back to the .env together.
        if (in_array('ai_api_key', $reset, true) && $this->atDefaults(['ai_base_url', 'ai_driver'], $settings)) {
            return;
        }

        $clear = (array) $this->input('clear', []);
        $moved = false;

        foreach (['ai_base_url' => 'studio.ai.base_url', 'ai_driver' => 'studio.ai.driver'] as $key => $config) {
            $current = rtrim(trim((string) config($config, '')), '/');
            $value = $settings[$key] ?? '';
            $changed = array_key_exists($key, $settings) && rtrim(trim(is_scalar($value) ? (string) $value : ''), '/') !== $current;
            $moved = $moved || $changed || in_array($key, $reset, true);
        }

        $key = $settings['ai_api_key'] ?? null;
        $typed = is_string($key) && trim($key) !== '' && ! in_array('ai_api_key', $reset, true);

        if ($moved && ! $typed && ! in_array('ai_api_key', $clear, true)) {
            $validator->errors()->add('settings.ai_api_key', __('studio.platform_settings_secret_again'));
        }
    }
}
