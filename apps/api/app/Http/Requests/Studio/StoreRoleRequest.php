<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/studio/roles {name, login?, createdb?, createrole?, connection_limit?, valid_until?, password?}
 *
 * The attributes of a role the Studio may set: never `superuser`, never
 * `bypassrls`. The password is quoted by the driver, never written to the log.
 */
class StoreRoleRequest extends FormRequest
{
    public const IDENTIFIER = '/^[a-z_][a-z0-9_]{0,62}$/';

    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('admin');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'regex:'.self::IDENTIFIER, 'not_regex:/^pg_/'],
            ...$this->attributeRules(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function attributeRules(): array
    {
        return [
            'login' => ['sometimes', 'boolean'],
            'createdb' => ['sometimes', 'boolean'],
            'createrole' => ['sometimes', 'boolean'],
            'connection_limit' => ['sometimes', 'nullable', 'integer', 'min:-1', 'max:100000'],
            'valid_until' => ['sometimes', 'nullable', 'date'],
            'password' => ['sometimes', 'nullable', 'string', 'min:8', 'max:128', 'not_regex:/\x00/'],
        ];
    }

    /** The password to set, if one was sent. */
    public function password(): ?string
    {
        $password = $this->input('password');

        return is_string($password) && $password !== '' ? $password : null;
    }
}
