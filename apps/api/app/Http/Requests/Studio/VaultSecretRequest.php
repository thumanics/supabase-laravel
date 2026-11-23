<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Body of the vault writes: `name` (creation only), `description`, `value`
 * (write-only; required to create, to rotate, optional to edit) and `version`
 * (rollback).
 */
class VaultSecretRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST') && $this->route('name') === null;
        $valueRequired = $creating || str_ends_with($this->path(), '/rotate');

        return [
            'name' => $creating ? ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:-]{1,158}$/', 'unique:vault_secrets,name'] : ['prohibited'],
            'description' => ['nullable', 'string', 'max:500'],
            'value' => [$valueRequired ? 'required' : 'nullable', 'string', 'max:16384'],
            'version' => [str_ends_with($this->path(), '/rollback') ? 'required' : 'prohibited', 'integer', 'min:1'],
        ];
    }
}
