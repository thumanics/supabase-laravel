<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Models\Platform\ProjectApiKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/studio/api-keys: a publishable or a secret API key for the
 * project the request is served for.
 */
class ProjectApiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'kind' => ['required', 'string', Rule::in([ProjectApiKey::PUBLISHABLE, ProjectApiKey::SECRET])],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ];
    }
}
