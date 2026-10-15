<?php

namespace SupabaseLaravel\Storage\Http\Requests;

/**
 * POST /object/list/{bucket} {prefix, limit, offset, sortBy: {column, order}, search}.
 */
class ListObjectsRequest extends StorageRequest
{
    public const SORT_COLUMNS = ['name', 'created_at', 'updated_at', 'last_accessed_at'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'prefix' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.(int) config('supabase-storage.list_max_limit', 1000)],
            'offset' => ['sometimes', 'integer', 'min:0'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sortBy' => ['sometimes', 'array'],
            'sortBy.column' => ['sometimes', 'string', 'in:'.implode(',', self::SORT_COLUMNS)],
            'sortBy.order' => ['sometimes', 'string', 'in:asc,desc,ASC,DESC'],
        ];
    }
}
