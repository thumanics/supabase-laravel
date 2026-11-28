<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/studio/functions {query}
 *
 * The text of ONE `CREATE [OR REPLACE] FUNCTION|PROCEDURE` statement. It is
 * run alone (the extended protocol refuses several), so a semicolon in the
 * body is no way to a second statement. The statement must start with that
 * command, and may not name a schema of the platform.
 */
class StoreFunctionRequest extends FormRequest
{
    private const START = '/^\s*create\s+(?:or\s+replace\s+)?(?:function|procedure)\s+(?:(?:"((?:[^"]|"")+)"|([A-Za-z_][A-Za-z0-9_$]*))\s*\.\s*)?/i';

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
            'query' => ['required', 'string', 'max:20000', $this->createStatement()],
        ];
    }

    /** The statement, without the trailing semicolons an SQL client adds. */
    public function sql(): string
    {
        return rtrim(trim((string) $this->validated('query')), "; \t\n\r");
    }

    private function createStatement(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (preg_match(self::START, (string) $value, $match) !== 1) {
                $fail(__('studio.function_statement'));

                return;
            }

            $quoted = ($match[1] ?? '') !== '' ? str_replace('""', '"', $match[1]) : null;
            $schema = strtolower($quoted ?? ($match[2] ?? ''));
            $system = array_map('strtolower', (array) config('studio.database_objects.system_schemas', []));

            if ($schema !== '' && (in_array($schema, $system, true) || str_starts_with($schema, 'pg_'))) {
                $fail(__('studio.function_schema'));
            }
        };
    }
}
