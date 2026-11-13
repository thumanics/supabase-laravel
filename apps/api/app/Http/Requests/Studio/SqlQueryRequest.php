<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/studio/sql {query, write?}
 */
class SqlQueryRequest extends FormRequest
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
            'query' => ['required', 'string', 'max:20000'],
            'write' => ['sometimes', 'boolean'],
        ];
    }

    /** The statement, without the trailing semicolons a SQL client adds. */
    public function sql(): string
    {
        return rtrim(trim((string) $this->validated('query')), "; \t\n\r");
    }
}
