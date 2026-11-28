<?php

namespace App\Http\Requests;

use App\Settings\AppSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AppSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'site_name' => ['required', 'string', 'max:255'],
            'site_description' => ['nullable', 'string'],
            'site_information' => ['nullable', 'string'],
            'site_subtitle' => ['nullable', 'string'],
            'site_logo' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp'],
            'site_active' => ['required'],
            'site_web' => ['required', 'string', 'max:20'],
            'site_theme' => ['sometimes', 'string', Rule::in(AppSettings::THEMES)],
        ];
    }
}
