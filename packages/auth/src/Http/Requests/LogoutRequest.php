<?php

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LogoutRequest extends FormRequest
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
            'scope' => ['sometimes', Rule::in(['local', 'global', 'others'])],
        ];
    }

    public function scope(): string
    {
        return (string) ($this->query('scope') ?: $this->input('scope', 'local'));
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['scope' => $this->scope()]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['scope.in' => 'The scope must be local, global or others.'];
    }
}
