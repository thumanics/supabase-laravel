<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Http\Controllers\Studio\PolicyController;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * POST /api/studio/policies {table, name, command, roles[], using?, check?, permissive?}
 *
 * `using` and `check` are SQL expressions: they cannot be bound, so they
 * are refused when they could end the clause they are written in (a
 * semicolon, a comment, parentheses that do not balance). The statement is
 * then run alone (see PolicyController::run).
 */
class StorePolicyRequest extends FormRequest
{
    public const COMMANDS = ['all', 'select', 'insert', 'update', 'delete'];

    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('admin');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $identifier = 'regex:'.PolicyController::IDENTIFIER;

        return [
            'table' => ['required', 'string', $identifier],
            'name' => ['required', 'string', $identifier],
            'command' => ['required', Rule::in(self::COMMANDS)],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', Rule::in(Rls::roleNames())],
            'permissive' => ['sometimes', 'boolean'],
            'using' => ['nullable', 'string', 'max:4000', $this->safeExpression(), Rule::requiredIf(fn (): bool => $this->input('command') !== 'insert' && blank($this->input('check')))],
            'check' => ['nullable', 'string', 'max:4000', $this->safeExpression(), Rule::prohibitedIf(fn (): bool => in_array($this->input('command'), ['select', 'delete'], true))],
        ];
    }

    /**
     * @return list<string>
     */
    public function roles(): array
    {
        return array_values((array) $this->validated('roles'));
    }

    public function expression(string $key): ?string
    {
        $value = trim((string) $this->validated($key, ''));

        return $value === '' ? null : $value;
    }

    private function safeExpression(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $expression = (string) $value;
            $depth = 0;

            foreach (str_split($expression) as $character) {
                $depth += $character === '(' ? 1 : ($character === ')' ? -1 : 0);
                if ($depth < 0) {
                    break;
                }
            }

            if ($depth !== 0 || str_contains($expression, ';') || str_contains($expression, '--') || str_contains($expression, '/*')) {
                $fail(__('studio.policy_expression'));
            }
        };
    }
}
