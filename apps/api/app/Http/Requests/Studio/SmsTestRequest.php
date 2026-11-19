<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/studio/sms/test {phone}: the number an administrator types, in
 * international format (`+33612345678`; spaces, dots and dashes are removed).
 */
class SmsTestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $phone = preg_replace('/[\s().-]+/', '', (string) $this->input('phone'));

        $this->merge(['phone' => is_string($phone) && str_starts_with($phone, '00') ? '+'.substr($phone, 2) : $phone]);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['phone' => ['required', 'string', 'regex:/^\+[1-9]\d{6,14}$/']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['phone.regex' => 'The number must be in international format, like +33612345678.'];
    }
}
