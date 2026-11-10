<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use SupabaseLaravel\Storage\Exceptions\StorageException;
use SupabaseLaravel\Storage\Support\ObjectStore;
use SupabaseLaravel\Storage\Support\PolicyCatalog;

/**
 * GET /storage/v1/admin/policies: the RLS state and policies of the storage
 * tables, for the Studio file explorer (read only, storage administrators).
 * The request runs under the administrator's own role: no service role is
 * involved, the catalog views are readable by every role.
 */
class AdminPolicyController extends Controller
{
    public function __construct(
        private readonly ObjectStore $store,
        private readonly PolicyCatalog $catalog,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->store->authorizer()->canManageBuckets($request->user())) {
            throw StorageException::forbidden('Only storage administrators can read the storage policies');
        }

        return response()->json($this->catalog->describe());
    }
}
