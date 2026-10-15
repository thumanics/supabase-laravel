<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A single row of a `managed` module. Everything the user typed lives in the
 * `data` jsonb document; the shape is enforced against the owning module's
 * schema by App\Services\Modules\ModuleRecordValidator.
 *
 * The `whereData*` / `orderByData` scopes are the only way the module engine
 * queries that document. Equality, membership and uniqueness are containment
 * tests (`data @> '{"key": value}'`) so they are served by the GIN index
 * `module_records_data_gin`; ranges and sorting compare jsonb values, so a
 * number orders as a number (`9 < 10`) instead of as text.
 *
 * `$key` must be a key declared by the module schema (lower snake_case, see
 * ModuleSchemaValidator::KEY_PATTERN); it is still always sent as a binding.
 */
class ModuleRecord extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'module_id',
        'data',
        'created_by',
    ];

    protected $attributes = [
        'data' => '{}',
    ];

    /**
     * jsonb comparison operators the range filters may use.
     */
    public const COMPARISON_OPERATORS = ['=', '!=', '<>', '>', '>=', '<', '<='];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'module_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class);
    }

    /**
     * `data @> '{"key": value}'` for the value and its text/number/boolean
     * twin: a filter typed in a query string arrives as `"5"` or `"true"` and
     * must still find the stored `5` or `true` (what `data->>'key' = ?` did).
     */
    public function scopeWhereDataEquals(Builder $query, string $key, mixed $value): Builder
    {
        return $this->whereDataEqualsAny($query, $key, [$value]);
    }

    /**
     * `IN` over a document key, as an OR of containments (one BitmapOr over
     * the GIN index).
     *
     * @param  array<int, mixed>  $values
     */
    public function scopeWhereDataIn(Builder $query, string $key, array $values): Builder
    {
        return $this->whereDataEqualsAny($query, $key, $values);
    }

    /**
     * Membership in an array value (multiselect): `data @> '{"key": [...]}'`.
     */
    public function scopeWhereDataHas(Builder $query, string $key, mixed $value): Builder
    {
        return $query->whereJsonContains($this->qualifyColumn('data'), [$key => array_values((array) $value)]);
    }

    /**
     * `data -> 'key' <op> value::jsonb`. The caller types `$value` after the
     * field (number, boolean or string) so the comparison is jsonb-typed.
     */
    public function scopeWhereDataCompares(Builder $query, string $key, string $operator, mixed $value): Builder
    {
        if (! in_array($operator, self::COMPARISON_OPERATORS, true)) {
            throw new \InvalidArgumentException("Unsupported jsonb comparison operator [{$operator}].");
        }

        return $query->whereRaw(
            $this->wrappedData($query).' -> CAST(? AS text) '.$operator.' CAST(? AS jsonb)',
            [$key, json_encode($value, JSON_THROW_ON_ERROR)]
        );
    }

    /**
     * Sort on a document key by jsonb value: numbers numerically, strings as
     * text, missing keys last when ascending.
     */
    public function scopeOrderByData(Builder $query, string $key, string $direction = 'asc'): Builder
    {
        $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';

        return $query->orderByRaw($this->wrappedData($query).' -> CAST(? AS text) '.$direction, [$key]);
    }

    /**
     * Every json value a filter value may be stored as.
     *
     * @return array<int, mixed>
     */
    public static function equalityCandidates(mixed $value): array
    {
        $candidates = [$value];

        if (is_string($value) && is_numeric($value)) {
            $candidates[] = $value + 0;
        } elseif (is_int($value) || is_float($value)) {
            $candidates[] = (string) $value;
        }

        if (is_string($value) && in_array(strtolower($value), ['true', 'false'], true)) {
            $candidates[] = strtolower($value) === 'true';
        }

        $unique = [];

        foreach ($candidates as $candidate) {
            if (! in_array($candidate, $unique, true)) {
                $unique[] = $candidate;
            }
        }

        return $unique;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private function whereDataEqualsAny(Builder $query, string $key, array $values): Builder
    {
        $column = $this->qualifyColumn('data');

        return $query->where(function (Builder $inner) use ($column, $key, $values): void {
            foreach ($values as $value) {
                foreach (self::equalityCandidates($value) as $candidate) {
                    $inner->orWhereJsonContains($column, [$key => $candidate]);
                }
            }
        });
    }

    private function wrappedData(Builder $query): string
    {
        return $query->getQuery()->getGrammar()->wrap($this->qualifyColumn('data'));
    }

    /**
     * The envelope every record endpoint returns.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'module_id' => $this->module_id,
            'data' => (array) ($this->data ?? []),
            'created_by' => $this->created_by,
            'created_at' => optional($this->created_at)->toJSON(),
            'updated_at' => optional($this->updated_at)->toJSON(),
        ];
    }
}
