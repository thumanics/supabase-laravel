<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;
use SupabaseLaravel\Auth\Rules\NotPwnedPassword;
use SupabaseLaravel\Auth\Services\PkceService;
use SupabaseLaravel\Auth\Support\UserRepresentation;

/**
 * Body of supabase-js `signUp({ email, password, options: { data } })`,
 * and of `signInAnonymously({ options: { data } })`: neither an e-mail nor
 * a phone (GoTrue then signs the person in anonymously, the password is
 * not read). `code_challenge` and `code_challenge_method` start a PKCE
 * flow; the other keys it sends (`gotrue_meta_security`...) are left
 * alone. Whether the address is free is NOT a rule: the controller answers
 * a taken address like a new one.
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
            'email' => ['nullable', 'required_with:password,phone', 'string', 'email', 'max:255'],
            'password' => ['nullable', 'required_with:email', 'string', 'max:1024', Password::defaults(), new NotPwnedPassword],
            'data' => ['sometimes', 'nullable', 'array', self::metadataSize()],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
        ] + PkceService::rules();
    }

    /**
     * Neither an e-mail nor a phone: an anonymous sign-in (GoTrue).
     */
    public function isAnonymous(): bool
    {
        return ! $this->filled('email') && ! $this->filled('phone');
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
            'email.required_with' => 'The email field is required.',
            'password.required_with' => 'The password field is required.',
        ];
    }
}
