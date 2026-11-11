<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use SupabaseLaravel\Vector\Actions\DescribeVector;
use SupabaseLaravel\Vector\Actions\QueueTableReindex;
use SupabaseLaravel\Vector\Http\Requests\AdminRequest;
use SupabaseLaravel\Vector\Http\Requests\ReindexTableRequest;
use SupabaseLaravel\Vector\Http\Resources\VectorStatusResource;
use SupabaseLaravel\Vector\Indexing\EmbeddedTableRegistry;
use SupabaseLaravel\Vector\Schema\VectorSchema;

/**
 * /vector/v1/admin: state of the package and re-indexing of a table, for
 * the Studio (https://supabase.com/docs/guides/ai). What comes from
 * config/vector.php is read-only.
 */
class AdminVectorController extends Controller
{
    public function status(AdminRequest $request, DescribeVector $describe): JsonResponse
    {
        return (new VectorStatusResource($describe->status()))->response();
    }

    public function reindex(
        ReindexTableRequest $request,
        string $table,
        EmbeddedTableRegistry $tables,
        VectorSchema $schema,
        QueueTableReindex $queue,
    ): JsonResponse {
        $embedded = $tables->find($table);

        abort_if($embedded === null, 404, "The table [{$table}] is not declared in vector.tables.");
        abort_unless((bool) config('vector.enabled', true), 409, 'The vector package is disabled (VECTOR_ENABLED).');
        abort_unless($schema->isInstalled(), 409, 'The pgvector extension is not installed on this PostgreSQL server.');

        return new JsonResponse(['data' => [
            'table' => $embedded->table,
            'queued' => $queue->handle($embedded, $request->force()),
            'force' => $request->force(),
        ]], 202);
    }
}
