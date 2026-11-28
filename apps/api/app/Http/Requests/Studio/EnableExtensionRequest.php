<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/studio/extensions {name, schema?}
 */
class EnableExtensionRequest extends FormRequest
{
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
            'name' => ['required', 'string', 'max:63', 'regex:/^[A-Za-z0-9_\-.]+$/'],
            'schema' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z_][a-z0-9_]{0,62}$/'],
        ];
    }
}
