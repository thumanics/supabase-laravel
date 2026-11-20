<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

/**
 * POST /api/studio/email-templates/{key}/{locale}/test: the draft of the editor
 * and the address the administrator typed.
 */
class EmailTemplateTestRequest extends EmailTemplateRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return parent::rules() + ['to' => ['required', 'string', 'email:rfc', 'max:254']];
    }
}
