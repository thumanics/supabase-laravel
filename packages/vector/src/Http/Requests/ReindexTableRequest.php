<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Http\Requests;

/**
 * POST /vector/v1/admin/tables/{table}/reindex {force?}: `force` recomputes
 * the rows whose source text did not change too (`vector:sync --force`).
 */
class ReindexTableRequest extends AdminRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['force' => ['sometimes', 'boolean']];
    }

    public function force(): bool
    {
        return $this->boolean('force');
    }
}
