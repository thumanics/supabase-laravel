<?php

namespace App\Http\Controllers;

use App\Models\Module;
use App\Models\ModuleRecord;
use App\Services\Modules\ModuleRecordValidator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Data endpoints of a `managed` module.
 *
 * The paths and payloads here are pinned by the Angular `GenericApiService`;
 * see the class docblock of each action. Nothing is generated: every request is
 * checked against the owning module's stored schema, and only keys declared by
 * that schema can ever reach a filter, a sort or the persisted document.
 */
class ModuleRecordController extends Controller
{
    /**
     * Range/inequality operators the search endpoint accepts, mapped to jsonb
     * comparisons. Equality (`=`, `eq`, `in`) is a containment test instead,
     * see ModuleRecord::scopeWhereDataEquals.
     */
    private const COMPARISONS = [
        '!=' => '!=',
        'ne' => '!=',
        '>' => '>',
        'gt' => '>',
        '>=' => '>=',
        'gte' => '>=',
        '<' => '<',
        'lt' => '<',
        '<=' => '<=',
        'lte' => '<=',
    ];

    private const EQUALITY = ['=', 'eq'];

    private const LIKE = ['like', 'contains'];

    public function __construct(private readonly ModuleRecordValidator $validator) {}

    /**
     * GET /api/modules/{module:slug}/records?page=&per_page=&limit=&sort=&direction=
     */
    public function index(Request $request, Module $module): JsonResponse
    {
        if ($guard = $this->guard($request, $module)) {
            return $guard;
        }

        $query = $module->records()->getQuery();
        $this->applySort($query, $module, $request);

        return $this->paginated($query, $module, $request);
    }

    /**
     * POST /api/modules/{module:slug}/records/search?page=&limit=
     * body: { "search": {"value": "..."}, "filters": [{"field","operator","value"}] }
     */
    public function search(Request $request, Module $module): JsonResponse
    {
        if ($guard = $this->guard($request, $module)) {
            return $guard;
        }

        $query = $module->records()->getQuery();

        $this->applyFullTextSearch($query, $module, $request->input('search.value'));
        $this->applyFilters($query, $module, (array) $request->input('filters', []));
        $this->applySort($query, $module, $request);

        return $this->paginated($query, $module, $request);
    }

    /**
     * GET /api/modules/{module:slug}/records/{record}
     */
    public function show(Request $request, Module $module, int $record): JsonResponse
    {
        if ($guard = $this->guard($request, $module)) {
            return $guard;
        }

        $entity = $this->findRecord($module, $record);

        if ($entity === null) {
            return $this->notFound('The requested record does not exist.');
        }

        return response()->json([
            'data' => $entity->toApiArray(),
            'message' => __('The record has been retrieved.'),
        ]);
    }

    /**
     * POST /api/modules/{module:slug}/records
     */
    public function store(Request $request, Module $module): JsonResponse
    {
        if ($guard = $this->guard($request, $module, 'create')) {
            return $guard;
        }

        $document = $this->validator->validate($module, $this->payload($request));

        $entity = new ModuleRecord([
            'module_id' => $module->id,
            'data' => $document,
            'created_by' => $request->user()?->getKey(),
        ]);
        $entity->save();

        return response()->json([
            'data' => $entity->toApiArray(),
            'message' => __('The record has been created.'),
        ], 201);
    }

    /**
     * PUT|PATCH /api/modules/{module:slug}/records/{record}
     */
    public function update(Request $request, Module $module, int $record): JsonResponse
    {
        if ($guard = $this->guard($request, $module, 'edit')) {
            return $guard;
        }

        $entity = $this->findRecord($module, $record);

        if ($entity === null) {
            return $this->notFound('The requested record does not exist.');
        }

        if ($refusal = $this->refuseForeignRecord($request, $entity)) {
            return $refusal;
        }

        $entity->data = $this->validator->validate($module, $this->payload($request), $entity);
        $entity->save();

        return response()->json([
            'data' => $entity->toApiArray(),
            'message' => __('The record has been updated.'),
        ]);
    }

    /**
     * DELETE /api/modules/{module:slug}/records/{record}
     */
    public function destroy(Request $request, Module $module, int $record): JsonResponse
    {
        if ($guard = $this->guard($request, $module, 'delete')) {
            return $guard;
        }

        $entity = $this->findRecord($module, $record);

        if ($entity === null) {
            return $this->notFound('The requested record does not exist.');
        }

        if ($refusal = $this->refuseForeignRecord($request, $entity)) {
            return $refusal;
        }

        $entity->delete();

        return response()->json([
            'data' => $entity->toApiArray(),
            'message' => __('The record has been deleted.'),
        ]);
    }

    /**
     * Changing or deleting a record is for the account that created it and
     * for administrators: seeing a module does not give a hand on the records
     * of the other accounts.
     */
    private function refuseForeignRecord(Request $request, ModuleRecord $record): ?JsonResponse
    {
        $user = $request->user();

        if ($user !== null && ($user->hasRole('admin') || (int) $record->created_by === (int) $user->getKey())) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'You can only change the records you created.',
        ], 403);
    }

    /**
     * Every guard the record endpoints share.
     *
     * Order matters: a disabled module is closed to EVERYONE, administrators
     * included, so the 404 comes first.
     */
    private function guard(Request $request, Module $module, ?string $action = null): ?JsonResponse
    {
        if (! $module->is_enabled) {
            return $this->notFound('This module is disabled.');
        }

        if (! $module->isVisibleTo($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'You are not allowed to access this module.',
            ], 403);
        }

        if (! $module->isManaged()) {
            return response()->json([
                'success' => false,
                'message' => "The module \"{$module->slug}\" is backed by the \"{$module->resource}\" API resource; use /api/{$module->resource} instead of the module record endpoints.",
            ], 400);
        }

        if ($action !== null && ! $module->allowsAction($action)) {
            return response()->json([
                'success' => false,
                'message' => "The \"{$action}\" action is disabled on this module.",
            ], 403);
        }

        return null;
    }

    /**
     * Returned explicitly rather than through abort(404): the global
     * NotFoundHttpException renderable in bootstrap/app.php rewrites aborts into
     * a 200 payload, which would hide the guard from the client.
     */
    private function notFound(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], 404);
    }

    private function findRecord(Module $module, int $record): ?ModuleRecord
    {
        return ModuleRecord::query()
            ->where('module_id', $module->id)
            ->whereKey($record)
            ->first();
    }

    /**
     * Accepts both `{...values}` and `{"data": {...values}}`.
     *
     * @return array<string, mixed>
     */
    private function payload(Request $request): array
    {
        $data = $request->input('data');

        if (is_array($data)) {
            return $data;
        }

        return $request->except(['data', 'page', 'per_page', 'limit', 'sort', 'direction', 'search', 'filters', '_method']);
    }

    private function paginated(Builder $query, Module $module, Request $request): JsonResponse
    {
        $perPage = $this->perPage($module, $request);
        $page = max(1, (int) $request->input('page', 1));

        /** @var LengthAwarePaginator $paginator */
        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $meta = [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (ModuleRecord $record) => $record->toApiArray())
                ->values()
                ->all(),
            'meta' => $meta,
            // The shared Angular list reads `pagination`, other screens read
            // `meta`. Both carry the identical payload so either client works.
            'pagination' => $meta,
        ]);
    }

    private function perPage(Module $module, Request $request): int
    {
        $requested = $request->input('per_page', $request->input('limit'));
        $perPage = is_numeric($requested) ? (int) $requested : (int) ($module->page_size ?: config('modules.default_page_size', 10));

        return max(1, min($perPage, (int) config('modules.max_page_size', 100)));
    }

    /**
     * `?sort=key&direction=asc|desc` — only on keys the schema declares.
     */
    private function applySort(Builder $query, Module $module, Request $request): void
    {
        $sort = $request->input('sort');
        $direction = strtolower((string) $request->input('direction', 'asc')) === 'desc' ? 'desc' : 'asc';

        if (is_string($sort) && in_array($sort, $module->fieldKeys(), true)) {
            $query->orderByData($sort, $direction);

            return;
        }

        $query->orderBy('created_at', $sort === null ? 'desc' : $direction)->orderBy('id', 'desc');
    }

    /**
     * Free-text search across every declared text-ish field.
     */
    private function applyFullTextSearch(Builder $query, Module $module, $value): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        $term = '%'.trim($value).'%';
        $textTypes = ['text', 'textarea', 'email', 'url', 'phone', 'richtext', 'select', 'date', 'datetime', 'number'];

        $searchable = array_values(array_filter(
            $module->fieldDefinitions(),
            static fn (array $field) => in_array($field['type'] ?? '', $textTypes, true)
        ));

        if ($searchable === []) {
            return;
        }

        $query->where(function (Builder $inner) use ($searchable, $term) {
            foreach ($searchable as $field) {
                $inner->orWhere('data->'.$field['key'], 'like', $term);
            }
        });
    }

    /**
     * `filters: [{field, operator, value}]` — unknown fields are ignored, never
     * interpolated: `$field` is checked against the schema key list first, so no
     * caller-controlled string ever reaches the query grammar.
     *
     * @param  array<int, mixed>  $filters
     */
    private function applyFilters(Builder $query, Module $module, array $filters): void
    {
        $fields = $module->fieldMap();

        foreach ($filters as $filter) {
            if (! is_array($filter)) {
                continue;
            }

            $field = $filter['field'] ?? null;

            if (! is_string($field) || ! array_key_exists($field, $fields)) {
                continue;
            }

            $value = $filter['value'] ?? null;
            $operator = strtolower((string) ($filter['operator'] ?? '='));
            $type = $fields[$field]['type'] ?? 'text';
            $path = 'data->'.$field;

            if (in_array($operator, ['in', 'not in'], true)) {
                $values = array_values(array_filter((array) $value, static fn ($item) => ! is_array($item) && $item !== null));

                if ($values === []) {
                    continue;
                }

                $operator === 'in'
                    ? $query->whereDataIn($field, $values)
                    : $query->whereNotIn($path, $values);

                continue;
            }

            if ($type === 'multiselect') {
                // A multiselect stores a json array: membership, not comparison.
                if ($value !== null) {
                    $query->whereDataHas($field, $value);
                }

                continue;
            }

            if ($value === null) {
                $operator === '!=' || $operator === 'ne'
                    ? $query->whereNotNull($path)
                    : $query->whereNull($path);

                continue;
            }

            if (is_array($value)) {
                continue;
            }

            if (in_array($operator, self::EQUALITY, true)) {
                $query->whereDataEquals($field, $value);

                continue;
            }

            if (in_array($operator, self::LIKE, true)) {
                $query->where($path, 'like', '%'.$value.'%');

                continue;
            }

            if (array_key_exists($operator, self::COMPARISONS)) {
                $query->whereDataCompares($field, self::COMPARISONS[$operator], $this->typedValue($value, $type));
            }
        }
    }

    /**
     * The json type a scalar filter value is compared as, after the field type,
     * so `amount > "9"` compares numbers and `reference > 9` compares text.
     */
    private function typedValue(mixed $value, string $type): mixed
    {
        return match (true) {
            $type === 'number' && is_numeric($value) => $value + 0,
            $type === 'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $value,
            default => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value,
        };
    }
}
