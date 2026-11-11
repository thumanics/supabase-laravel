<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use SupabaseLaravel\Realtime\Authorization\AdminGate;

/**
 * Every /realtime/v1/admin request: administrators only (403 otherwise),
 * checked before validation. Used as is by the routes without a body.
 */
class AdminRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(AdminGate::class)->allows($this->user());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
