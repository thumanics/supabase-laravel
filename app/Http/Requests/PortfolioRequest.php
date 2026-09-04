<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;
use Orion\Http\Requests\Request;

/**
 * Validation of a portfolio. Every enumerated value is read from
 * config/assets.php so adding a currency never touches this class.
 */
class PortfolioRequest extends Request
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function storeRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:190'],
            'slug' => ['nullable', 'string', 'max:190', 'unique:portfolios,slug'],
            'description' => ['nullable', 'string', 'max:5000'],
            'manager' => ['nullable', 'string', 'max:190'],
            'currency' => ['nullable', 'string', 'size:3', Rule::in($this->currencies())],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function updateRules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:190'],
            'slug' => [
                'sometimes',
                'required',
                'string',
                'max:190',
                Rule::unique('portfolios', 'slug')->ignore($this->route('portfolio'), 'id'),
            ],
            'description' => ['nullable', 'string', 'max:5000'],
            'manager' => ['nullable', 'string', 'max:190'],
            'currency' => ['sometimes', 'required', 'string', 'size:3', Rule::in($this->currencies())],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function currencies(): array
    {
        return array_values((array) config('assets.currencies', []));
    }
}
