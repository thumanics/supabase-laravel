<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use SupabaseLaravel\Realtime\Actions\CreatePublication;
use SupabaseLaravel\Realtime\Actions\DeletePublication;
use SupabaseLaravel\Realtime\Actions\DescribePublications;
use SupabaseLaravel\Realtime\Http\Requests\AdminRequest;
use SupabaseLaravel\Realtime\Http\Requests\StorePublicationRequest;
use SupabaseLaravel\Realtime\Http\Resources\PublicationResource;

/**
 * /realtime/v1/admin/publications: the published tables, for the Studio
 * (the dashboard page of the `supabase_realtime` publication,
 * https://supabase.com/docs/guides/realtime/postgres-changes).
 */
class AdminPublicationController extends Controller
{
    public function index(AdminRequest $request, DescribePublications $describe): JsonResponse
    {
        return PublicationResource::collection($describe->publications())
            ->additional(['meta' => [
                'enabled' => (bool) config('realtime.enabled', true),
                'publishable' => $describe->publishable(),
                'rooms' => $describe->openRooms(),
            ]])
            ->response();
    }

    public function store(StorePublicationRequest $request, CreatePublication $create, DescribePublications $describe): JsonResponse
    {
        $publication = $create->handle(
            $request->table(),
            $request->events(),
            $request->visibility(),
            $request->hidden(),
            $request->user()?->getAuthIdentifier(),
        );

        return (new PublicationResource($describe->row($publication, true, $publication->events)))
            ->response()
            ->setStatusCode(201);
    }

    public function destroy(AdminRequest $request, string $table, DeletePublication $delete): Response
    {
        $removed = $delete->handle($table);

        abort_if($removed === null, 404, "The table [{$table}] is not published from the Studio.");
        abort_if($removed === false, 409, "The table [{$table}] is declared in config/realtime.php: remove it there.");

        return response()->noContent();
    }
}
