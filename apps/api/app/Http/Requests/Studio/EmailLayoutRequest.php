<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/studio/email-templates/layout: accent colour, logo switch and the
 * footer text of each language.
 */
class EmailLayoutRequest extends FormRequest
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
        return [
            'accent_color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'show_logo' => ['required', 'boolean'],
            'footer_text' => ['nullable', 'array'],
            'footer_text.fr' => ['nullable', 'string', 'max:500'],
            'footer_text.en' => ['nullable', 'string', 'max:500'],
            'footer_text.pt' => ['nullable', 'string', 'max:500'],
        ];
    }
}
