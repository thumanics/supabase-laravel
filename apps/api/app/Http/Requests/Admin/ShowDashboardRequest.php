<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /api/admin/dashboard: the period of the daily series. The route is
 * behind `role:admin`; the request checks it again.
 */
class ShowDashboardRequest extends FormRequest
{
    public const PERIODS = [7, 30];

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
            'days' => ['sometimes', 'integer', Rule::in(self::PERIODS)],
        ];
    }

    public function days(): int
    {
        return (int) ($this->validated('days') ?? self::PERIODS[0]);
    }
}
