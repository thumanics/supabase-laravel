<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;
use SupabaseLaravel\Webhooks\WebhooksServiceProvider;

/**
 * GET /api/webhooks/{id}/deliveries?status=&per_page=&page=
 */
class ListDeliveriesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows(WebhooksServiceProvider::ABILITY);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', Rule::in(WebhookDelivery::STATUSES)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function status(): ?string
    {
        $status = $this->validated('status');

        return is_string($status) ? $status : null;
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? 50);
    }
}
