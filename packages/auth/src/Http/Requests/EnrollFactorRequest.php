<?php

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use SupabaseLaravel\Auth\Models\MfaFactor;

class EnrollFactorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'factor_type' => ['required', Rule::in([MfaFactor::TYPE_TOTP, MfaFactor::TYPE_EMAIL, MfaFactor::TYPE_WEBAUTHN])],
            'friendly_name' => ['sometimes', 'nullable', 'string', 'max:128'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'factor_type.required' => 'The factor_type field is required.',
            'factor_type.in' => 'The factor_type must be totp, email or webauthn.',
        ];
    }
}
