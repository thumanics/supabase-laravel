<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use SupabaseLaravel\Auth\Rules\NotPwnedPassword;
use SupabaseLaravel\Auth\Services\AdminUserService;
use SupabaseLaravel\Auth\Support\BanDuration;
use SupabaseLaravel\Auth\Support\ServiceRole;

/**
 * Body of supabase-js `auth.admin.createUser({ email, phone?, password?,
 * email_confirm?, phone_confirm?, user_metadata?, app_metadata?,
 * ban_duration?, role? })`. An account always has an address here
 * (`users.email` is required): a phone-only account is refused.
 */
class AdminCreateUserRequest extends FormRequest
{
    /**
     * An administrator (the route gate checked the role), or the service
     * the gate admitted (ServiceRole).
     */
    public function authorize(): bool
    {
        return $this->user() !== null || ServiceRole::marked($this);
    }

    /**
     * Addresses are compared without their case.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
        ] + self::sharedRules();
    }

    /**
     * The rules of every field but the address, shared with the update.
     *
     * @return array<string, mixed>
     */
    public static function sharedRules(): array
    {
        return [
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'password' => ['sometimes', 'nullable', 'string', 'max:1024', Password::defaults(), new NotPwnedPassword],
            'email_confirm' => ['sometimes', 'boolean'],
            'phone_confirm' => ['sometimes', 'boolean'],
            'user_metadata' => ['sometimes', 'nullable', 'array', SignupRequest::metadataSize()],
            'app_metadata' => ['sometimes', 'nullable', 'array', SignupRequest::metadataSize()],
            'ban_duration' => ['sometimes', 'nullable', 'string', 'max:16', self::banDuration()],
            'role' => ['sometimes', 'nullable', 'string', Rule::in(array_merge([AdminUserService::DEFAULT_ROLE], AdminUserService::assignableRoles()))],
        ];
    }

    /**
     * Supabase `ban_duration` ("30m", "1h", "24h", "7d", minutes, "none"),
     * capped like POST .../ban.
     */
    public static function banDuration(): Closure
    {
        $max = (int) config('supabase-auth.ban.max_duration_minutes', 525600);

        return static function (string $attribute, mixed $value, Closure $fail) use ($max): void {
            if (! BanDuration::isValid((string) $value)) {
                $fail('The ban duration is invalid (expected 30m, 1h, 24h, 7d, a number of minutes or none).');

                return;
            }

            $minutes = BanDuration::toMinutes((string) $value);
            if ($minutes !== null && $minutes > $max) {
                $fail("The ban duration cannot exceed {$max} minutes.");
            }
        };
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'An email address is required: accounts without one are not supported.',
            'role.in' => 'This role cannot be given.',
        ];
    }
}
