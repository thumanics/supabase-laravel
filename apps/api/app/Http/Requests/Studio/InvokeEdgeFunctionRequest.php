<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST /api/studio/edge-functions/{slug}/invoke {method?, path?, headers?, body?}
 *
 * The test call of the Studio: the request the function receives (sent by
 * the API to the runtime, `verify_jwt` aside). `path` is what follows the
 * name (`/sub/path?query`), `headers` a map of header names to values,
 * `body` the text sent as it is (read from the raw JSON: the global
 * TrimStrings middleware would change it).
 */
class InvokeEdgeFunctionRequest extends FormRequest
{
    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD'];

    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('admin');
    }

    protected function prepareForValidation(): void
    {
        $raw = json_decode((string) $this->getContent(), true);

        if (is_array($raw) && array_key_exists('body', $raw)) {
            $this->merge(['body' => $raw['body']]);
        }
        if ($this->has('method')) {
            $this->merge(['method' => strtoupper((string) $this->input('method'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'method' => ['sometimes', Rule::in(self::METHODS)],
            'path' => ['nullable', 'string', 'max:512', 'regex:/^[A-Za-z0-9\/_.~%?=&+,:@!$\'()*;-]*$/'],
            'headers' => ['sometimes', 'array', 'max:30'],
            'headers.*' => ['nullable', 'string', 'max:4096'],
            'body' => ['nullable', 'string', 'max:'.max(1024, (int) config('functions.max_bytes', 2 * 1024 * 1024))],
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach (array_keys((array) $this->input('headers', [])) as $name) {
                    if (preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,100}$/', (string) $name) !== 1) {
                        $validator->errors()->add('headers', 'A header name is not valid.');

                        return;
                    }
                }
            },
        ];
    }

    public function invocationMethod(): string
    {
        return (string) $this->input('method', 'POST');
    }

    /**
     * @return array<string, string>
     */
    public function invocationHeaders(): array
    {
        $headers = [];
        foreach ((array) $this->input('headers', []) as $name => $value) {
            $headers[(string) $name] = (string) $value;
        }

        return $headers;
    }
}
