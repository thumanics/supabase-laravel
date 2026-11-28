<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;
use SupabaseLaravel\Auth\Rules\NotPwnedPassword;
use SupabaseLaravel\Auth\Support\UserRepresentation;

/**
 * Body of supabase-js `signUp({ email, password, options: { data } })`.
 * The other keys it sends (`gotrue_meta_security`, `code_challenge`...) are
 * left alone. Whether the address is free is NOT a rule: the controller
 * answers a taken address like a new one.
 */
class SignupRequest extends FormRequest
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
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1024', Password::defaults(), new NotPwnedPassword],
            'data' => ['sometimes', 'nullable', 'array', self::metadataSize()],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }

    /**
     * The metadata travels in every access token: a few kilobytes at most.
     */
    public static function metadataSize(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $encoded = json_encode($value);

            if ($encoded === false || strlen($encoded) > UserRepresentation::MAX_USER_METADATA_BYTES) {
                $fail('The '.$attribute.' field must not be larger than '.UserRepresentation::MAX_USER_METADATA_BYTES.' bytes.');
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        $data = $this->input('data');

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'The email field is required.',
            'password.required' => 'The password field is required.',
        ];
    }
}
