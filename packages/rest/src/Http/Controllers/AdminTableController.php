<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use SupabaseLaravel\Rest\Actions\ListTablePolicies;
use SupabaseLaravel\Rest\Http\Requests\AdminRequest;
use SupabaseLaravel\Rest\Http\Resources\ExposedTableResource;
use SupabaseLaravel\Rest\Http\Resources\TableSecurityResource;
use SupabaseLaravel\Rest\Schema\ExposedSchema;

/**
 * `GET /rest/v1/admin/tables` and `GET /rest/v1/admin/tables/{table}/policies`:
 * the catalogue behind the Studio's table editor, what Supabase Studio reads
 * through postgres-meta (https://supabase.com/docs/guides/database/tables).
 * Administrators only (AdminRequest); the rows themselves still go through
 * /rest/v1/{table} under the caller's own role and policies.
 */
class AdminTableController
{
    public function __construct(
        private readonly ExposedSchema $schema,
        private readonly ListTablePolicies $policies,
    ) {}

    /**
     * Every exposed table (PostgREST's `openapi-mode = ignore-privileges`:
     * an administrator sees the whole catalogue), sorted by name.
     */
    public function index(AdminRequest $request): AnonymousResourceCollection
    {
        return ExposedTableResource::collection($this->schema->tables());
    }

    public function policies(AdminRequest $request, string $table): TableSecurityResource
    {
        return new TableSecurityResource(($this->policies)($table));
    }
}
