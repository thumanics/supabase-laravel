<?php

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReauthenticateRequest extends FormRequest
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
            'password' => ['required_without:code', 'nullable', 'string', 'max:1024'],
            'factor_id' => ['required_with:code', 'nullable', 'uuid'],
            'code' => ['required_without:password', 'nullable', 'string', 'max:16'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.required_without' => 'A password or a factor code is required.',
            'code.required_without' => 'A password or a factor code is required.',
            'factor_id.required_with' => 'The factor_id is required with a code.',
        ];
    }
}
