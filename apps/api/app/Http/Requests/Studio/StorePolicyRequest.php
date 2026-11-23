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

    /** One scan from the left: a dollar-quoted string, a string, a quoted identifier. */
    private const LITERALS = '/(?<![A-Za-z0-9_$\x80-\xff])\$([A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*|)\$.*?\$\1\$|\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"/s';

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
            if (! self::isSafeExpression((string) $value)) {
                $fail(__('studio.policy_expression'));
            }
        };
    }

    /**
     * Can the expression be written between the parentheses of a clause
     * without ending it? No semicolon, no comment, and parentheses that
     * balance once the string literals ('…', $tag$…$tag$) and the quoted
     * identifiers ("…") are taken out: a parenthesis inside them is not one,
     * and the first `)` that closes more than was opened ends the clause.
     * A backslash before a quote, and a quote or a dollar sign that is left
     * over (never closed, or not an opening one), are
     * refused, since the server may not read them the way this scan does.
     */
    /** The literal lexer, shared with the AI assistant's read-only check. */
    public static function literalsPattern(): string
    {
        return self::LITERALS;
    }

    public static function isSafeExpression(string $expression): bool
    {
        foreach ([';', '--', '/*', "\\'"] as $forbidden) {
            if (str_contains($expression, $forbidden)) {
                return false;
            }
        }

        $bare = preg_replace(self::LITERALS, ' ', $expression);

        if (! is_string($bare) || preg_match('/[\'"$]/', $bare) === 1) {
            return false;
        }

        $depth = 0;

        foreach (str_split($bare) as $character) {
            $depth += $character === '(' ? 1 : ($character === ')' ? -1 : 0);

            if ($depth < 0) {
                return false;
            }
        }

        return $depth === 0;
    }
}
