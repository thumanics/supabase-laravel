<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use SupabaseLaravel\Realtime\Publications\Publication;
use SupabaseLaravel\Realtime\Publications\PublicationGuard;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Realtime\Schema\PublicationSchema;

/**
 * POST /realtime/v1/admin/publications {table, events?, visibility?, hidden?}.
 *
 * Refused: the package's own tables (outbox, subscriptions, stored
 * publications: the trigger would recurse), a table the schema does not
 * know, a table already published (config or Studio), a hidden column the
 * table does not have, a table of config('realtime.unpublishable') (tokens,
 * sessions, queue and cache internals) and the `table` visibility on a
 * table whose row level security filters by row.
 */
class StorePublicationRequest extends AdminRequest
{
    private const IDENTIFIER = 'regex:/^[A-Za-z_][A-Za-z0-9_]*$/';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'table' => ['required', 'string', 'max:63', self::IDENTIFIER],
            'events' => ['sometimes', 'array', 'min:1'],
            'events.*' => ['string', 'distinct', Rule::in(Publication::EVENTS)],
            'visibility' => ['sometimes', 'string', Rule::in([Publication::VISIBILITY_ROW, Publication::VISIBILITY_TABLE])],
            'hidden' => ['sometimes', 'array', 'max:100'],
            'hidden.*' => ['string', 'max:63', 'distinct', self::IDENTIFIER],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $table = $this->table();
            $registry = app(PublicationRegistry::class);
            $builder = app(PublicationSchema::class)->connection()->getSchemaBuilder();

            if (in_array($table, $registry->reservedTables(), true)) {
                $validator->errors()->add('table', "The table [{$table}] belongs to the realtime package and cannot be published.");

                return;
            }

            if ($registry->unpublishable($table)) {
                $validator->errors()->add('table', "The table [{$table}] holds secrets or internals and cannot be published.");

                return;
            }

            if (! $builder->hasTable($table)) {
                $validator->errors()->add('table', "The table [{$table}] does not exist.");

                return;
            }

            if ($registry->has($table)) {
                $validator->errors()->add('table', "The table [{$table}] is already published.");

                return;
            }

            $unknown = array_diff($this->hidden(), $builder->getColumnListing($table));

            if ($unknown !== []) {
                $validator->errors()->add('hidden', 'Unknown column(s): '.implode(', ', $unknown).'.');
            }

            if ($this->visibility() === Publication::VISIBILITY_TABLE && app(PublicationGuard::class)->filtersByRow($table)) {
                $validator->errors()->add('visibility', "The rows of [{$table}] are filtered by its policies: only the 'row' visibility is allowed.");
            }
        });
    }

    public function table(): string
    {
        return (string) $this->input('table');
    }

    /**
     * @return list<string>
     */
    public function events(): array
    {
        $events = array_map('strval', (array) $this->input('events', Publication::EVENTS));

        // Always in the order insert, update, delete.
        return array_values(array_intersect(Publication::EVENTS, $events));
    }

    public function visibility(): string
    {
        return (string) $this->input('visibility', Publication::VISIBILITY_ROW);
    }

    /**
     * @return list<string>
     */
    public function hidden(): array
    {
        return array_values(array_map('strval', (array) $this->input('hidden', [])));
    }
}
