<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use SupabaseLaravel\Vector\Authorization\AdminGate;

/**
 * Every /vector/v1/admin request: administrators only (403 otherwise),
 * checked before validation.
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
