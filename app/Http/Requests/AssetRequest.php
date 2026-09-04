<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;
use Orion\Http\Requests\Request;

/**
 * Validation of a physical asset. `type`, `status`, `capacity_unit` and
 * `currency` are checked against config/assets.php, which is the single place
 * the domain's enumerations live.
 */
class AssetRequest extends Request
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function storeRules(): array
    {
        return [
            'portfolio_id' => ['required', 'integer', 'exists:portfolios,id'],
            'name' => ['required', 'string', 'max:190'],
            'slug' => ['nullable', 'string', 'max:190', 'unique:assets,slug'],
            'reference' => ['nullable', 'string', 'max:120', 'unique:assets,reference'],
            'type' => ['required', 'string', Rule::in($this->types())],
            'status' => ['nullable', 'string', Rule::in($this->statuses())],
            'operator' => ['nullable', 'string', 'max:190'],
            'country_id' => ['nullable', 'integer', 'exists:countries,id'],
            'site' => ['nullable', 'string', 'max:190'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'capacity_value' => ['nullable', 'numeric', 'min:0'],
            'capacity_unit' => ['nullable', 'string', 'max:20'],
            'commissioned_at' => ['nullable', 'date'],
            'expected_annual_production' => ['nullable', 'numeric', 'min:0'],
            'expected_annual_revenue' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3', Rule::in($this->currencies())],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function updateRules(): array
    {
        $key = $this->route('asset');

        return [
            'portfolio_id' => ['sometimes', 'required', 'integer', 'exists:portfolios,id'],
            'name' => ['sometimes', 'required', 'string', 'max:190'],
            'slug' => [
                'sometimes',
                'required',
                'string',
                'max:190',
                Rule::unique('assets', 'slug')->ignore($key, 'id'),
            ],
            'reference' => [
                'nullable',
                'string',
                'max:120',
                Rule::unique('assets', 'reference')->ignore($key, 'id'),
            ],
            'type' => ['sometimes', 'required', 'string', Rule::in($this->types())],
            'status' => ['sometimes', 'required', 'string', Rule::in($this->statuses())],
            'operator' => ['nullable', 'string', 'max:190'],
            'country_id' => ['nullable', 'integer', 'exists:countries,id'],
            'site' => ['nullable', 'string', 'max:190'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'capacity_value' => ['nullable', 'numeric', 'min:0'],
            'capacity_unit' => ['nullable', 'string', 'max:20'],
            'commissioned_at' => ['nullable', 'date'],
            'expected_annual_production' => ['nullable', 'numeric', 'min:0'],
            'expected_annual_revenue' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3', Rule::in($this->currencies())],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function types(): array
    {
        return array_keys((array) config('assets.types', []));
    }

    /**
     * @return array<int, string>
     */
    private function statuses(): array
    {
        return array_values((array) config('assets.statuses', []));
    }

    /**
     * @return array<int, string>
     */
    private function currencies(): array
    {
        return array_values((array) config('assets.currencies', []));
    }
}
