<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\JobStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /api/admin/jobs: filters of the job history. The route is behind
 * `role:admin`; the request checks it again.
 */
class ListJobHistoryRequest extends FormRequest
{
    public const STATUSES = [
        JobStatus::STATUS_QUEUED,
        JobStatus::STATUS_EXECUTING,
        JobStatus::STATUS_FINISHED,
        JobStatus::STATUS_FAILED,
        JobStatus::STATUS_RETRYING,
    ];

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
            'status' => ['sometimes', 'string', Rule::in(self::STATUSES)],
            'queue' => ['sometimes', 'string', 'max:100'],
            'connection' => ['sometimes', 'string', 'max:64'],
            'type' => ['sometimes', 'string', 'max:255'],
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'failed_only' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.in' => 'The status must be one of: '.implode(', ', self::STATUSES).'.',
            'to.after_or_equal' => 'The end of the period must not precede its start.',
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? 25);
    }
}
