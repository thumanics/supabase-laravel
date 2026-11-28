<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/studio/triggers {schema, table, name, timing, events[], orientation?, function_schema, function}
 *
 * Every name is an identifier that is quoted; the table and the function
 * are looked up in the catalogs by the controller.
 */
class StoreTriggerRequest extends FormRequest
{
    public const IDENTIFIER = '/^[a-z_][a-z0-9_]{0,62}$/';

    public const TIMINGS = ['before', 'after', 'instead of'];

    public const EVENTS = ['insert', 'update', 'delete', 'truncate'];

    public const ORIENTATIONS = ['row', 'statement'];

    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('admin');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $identifier = 'regex:'.self::IDENTIFIER;

        return [
            'schema' => ['required', 'string', $identifier],
            'table' => ['required', 'string', $identifier],
            'name' => ['required', 'string', $identifier],
            'timing' => ['required', Rule::in(self::TIMINGS)],
            'events' => ['required', 'array', 'min:1', 'max:4'],
            'events.*' => ['distinct', Rule::in(self::EVENTS)],
            'orientation' => ['sometimes', Rule::in(self::ORIENTATIONS)],
            'function_schema' => ['required', 'string', $identifier],
            'function' => ['required', 'string', $identifier],
        ];
    }

    /**
     * @return list<string>
     */
    public function events(): array
    {
        return array_values((array) $this->validated('events'));
    }
}
