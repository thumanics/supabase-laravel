<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use SupabaseLaravel\Webhooks\WebhooksServiceProvider;

/**
 * GET /api/webhooks/tables and POST /api/webhooks/{id}/test: no input, the
 * `manage-webhooks` Gate is checked again here (like WebhookRequest).
 */
class WebhookActionRequest extends FormRequest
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
        return [];
    }
}
