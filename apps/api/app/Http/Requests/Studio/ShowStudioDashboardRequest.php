<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /api/studio/dashboard: the period of the figures. The route is behind
 * `role:admin`; the request checks it again.
 */
class ShowStudioDashboardRequest extends FormRequest
{
    public const PERIODS = ['24h', '7d', '30d'];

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
            'period' => ['sometimes', 'string', Rule::in(self::PERIODS)],
        ];
    }

    public function period(): string
    {
        return (string) ($this->validated('period') ?? '7d');
    }
}
