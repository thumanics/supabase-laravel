<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Services\Studio\Ai\AiAssistant;
use App\Services\Studio\Ai\AiSchemaContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/studio/ai/generate {action, prompt, table?}
 */
class AiAssistantRequest extends FormRequest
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
            'action' => ['required', 'string', Rule::in(AiAssistant::ACTIONS)],
            'prompt' => ['required', 'string', 'min:3', 'max:'.max(3, (int) config('studio.ai.max_prompt_chars', 2000))],
            'table' => ['nullable', 'required_if:action,policy', 'string', 'regex:'.AiSchemaContext::IDENTIFIER],
        ];
    }
}
