<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Services\Mail\MailTemplates;
use App\Services\Mail\TemplateCatalogue;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/studio/email-templates/{key}/{locale} and the preview / test
 * endpoints: {subject, preheader?, body}. Besides the length limits, the
 * template language is checked (unknown variable, unclosed tag, raw tag on a
 * non-URL variable...): the errors come back on the field concerned.
 */
class EmailTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'max:300'],
            'preheader' => ['nullable', 'string', 'max:300'],
            'body' => ['required', 'string', 'max:20000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || $this->templateKey() === null) {
                return;
            }

            $errors = app(MailTemplates::class)->validate(
                (string) $this->templateKey(),
                (string) $this->input('subject'),
                (string) $this->input('preheader', ''),
                (string) $this->input('body'),
            );

            foreach ($errors as $field => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add($field, $message);
                }
            }
        });
    }

    public function templateKey(): ?string
    {
        $key = $this->route('key') ?? $this->input('key');

        return is_string($key) && app(TemplateCatalogue::class)->has($key) ? $key : null;
    }
}
