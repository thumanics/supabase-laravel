<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Models\EdgeFunction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /api/studio/edge-functions/{slug} {name?, verify_jwt?, status?}
 *
 * The settings of a function, its code untouched: `verify_jwt` (the relay
 * asks for a user or a key of the project), `status` ACTIVE or INACTIVE
 * (served or 404), the display name.
 */
class UpdateEdgeFunctionRequest extends FormRequest
{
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
            'name' => ['sometimes', 'string', 'min:1', 'max:120'],
            'verify_jwt' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(EdgeFunction::STATUSES)],
        ];
    }

    /**
     * @return array{name?: string, verify_jwt?: bool, status?: string}
     */
    public function settings(): array
    {
        $settings = [];
        if ($this->has('name')) {
            $settings['name'] = (string) $this->input('name');
        }
        if ($this->has('verify_jwt')) {
            $settings['verify_jwt'] = $this->boolean('verify_jwt');
        }
        if ($this->has('status')) {
            $settings['status'] = (string) $this->input('status');
        }

        return $settings;
    }
}
