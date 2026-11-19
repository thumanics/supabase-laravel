<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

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
        });
    }
}
