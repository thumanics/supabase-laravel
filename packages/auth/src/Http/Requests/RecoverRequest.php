<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use SupabaseLaravel\Auth\Services\PkceService;

/**
 * Body of supabase-js `resetPasswordForEmail(email)` (POST /auth/v1/recover)
 * and of `resend({ type, email })` (POST /auth/v1/resend), with the PKCE
 * challenge of a client created with `flowType: 'pkce'`.
 */
class RecoverRequest extends FormRequest
{
    public const RESEND_TYPES = ['signup', 'email_change'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = ['email' => ['required', 'string', 'email', 'max:255']] + PkceService::rules();

        if ($this->routeIs('supabase-auth.resend')) {
            $rules['type'] = ['required', Rule::in(self::RESEND_TYPES)];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'The email field is required.',
            'type.in' => 'Unsupported type: signup or email_change.',
        ];
    }
}
