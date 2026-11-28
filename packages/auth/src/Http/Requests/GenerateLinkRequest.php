<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use SupabaseLaravel\Auth\Rules\NotPwnedPassword;
use SupabaseLaravel\Auth\Services\AdminLinkService;
use SupabaseLaravel\Auth\Support\ServiceRole;

/**
 * Body of supabase-js `auth.admin.generateLink({ type, email, password?,
 * newEmail?, options: { data?, redirectTo? } })`: it sends `new_email`,
 * `data` and `redirectTo` in the body and `redirect_to` in the query.
 */
class GenerateLinkRequest extends FormRequest
{
    /**
     * An administrator (the route gate checked the role), or the service
     * the gate admitted (ServiceRole).
     */
    public function authorize(): bool
    {
        return $this->user() !== null || ServiceRole::marked($this);
    }

    protected function prepareForValidation(): void
    {
        foreach (['email', 'new_email'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => Str::lower(trim($this->input($field)))]);
            }
        }

        if (! $this->filled('redirect_to') && is_string($this->input('redirectTo'))) {
            $this->merge(['redirect_to' => $this->input('redirectTo')]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(AdminLinkService::TYPES)],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['nullable', 'exclude_unless:type,signup', 'string', 'max:1024', Password::defaults(), new NotPwnedPassword],
            'new_email' => ['nullable', 'required_if:type,email_change_current,email_change_new', 'string', 'email', 'max:255'],
            'data' => ['sometimes', 'nullable', 'array', SignupRequest::metadataSize()],
            'redirect_to' => ['sometimes', 'nullable', 'string', 'max:2048'],
        ];
    }

    /**
     * @return array{email: string, password: string|null, data: array<array-key, mixed>|null, new_email: string|null, redirect_to: string|null}
     */
    public function linkInput(): array
    {
        $data = $this->input('data');

        return [
            'email' => (string) $this->input('email'),
            'password' => $this->filled('password') && $this->input('type') === 'signup' ? (string) $this->input('password') : null,
            'data' => is_array($data) ? $data : null,
            'new_email' => $this->filled('new_email') ? (string) $this->input('new_email') : null,
            'redirect_to' => $this->filled('redirect_to') ? (string) $this->input('redirect_to') : null,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'type.in' => 'Unsupported link type.',
        ];
    }
}
