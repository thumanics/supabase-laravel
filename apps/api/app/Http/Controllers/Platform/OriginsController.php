<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Models\Platform\ProjectOrigin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OriginsController extends PlatformController
{
    private const HOST = '(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*';

    /** Exact origin: http(s)://host[:port], lowercase, no path. */
    private const CORS_PATTERN = '/^https?:\/\/'.self::HOST.'(?::[0-9]{1,5})?$/';

    /** Sanctum stateful entry: host[:port]. */
    private const STATEFUL_PATTERN = '/^'.self::HOST.'(?::[0-9]{1,5})?$/';

    public function index(string $ref): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $rows = ProjectOrigin::query()->where('project_id', $project->id)->orderBy('id')->get();

        return response()->json(['data' => $rows->map(fn (ProjectOrigin $o): array => $this->present($o))->all()]);
    }

    public function store(Request $request, string $ref): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $input = $this->validated($request, [
            'kind' => ['required', 'string', 'in:cors,stateful'],
            'origin' => ['required', 'string', 'max:255'],
        ]);

        if ($input instanceof JsonResponse) {
            return $input;
        }

        $kind = (string) $input['kind'];
        $origin = (string) $input['origin'];
        $pattern = $kind === 'cors' ? self::CORS_PATTERN : self::STATEFUL_PATTERN;

        if (preg_match($pattern, $origin) !== 1 || ! $this->portIsValid($origin)) {
            return response()->json([
                'error' => 'validation_failed',
                'message' => $kind === 'cors'
                    ? 'A CORS origin is scheme://host[:port] in lowercase, http or https, without a path.'
                    : 'A stateful domain is host[:port] in lowercase.',
                'errors' => ['origin' => ['invalid']],
            ], 422);
        }

        if (ProjectOrigin::query()->where('project_id', $project->id)->where('kind', $kind)->where('origin', $origin)->exists()) {
            return $this->error(409, 'origin_exists', 'This origin is already registered for the project.');
        }

        $row = ProjectOrigin::query()->create(['project_id' => $project->id, 'kind' => $kind, 'origin' => $origin]);

        $this->applied($request, $project, 'origin.add');

        return response()->json(['data' => $this->present($row)], 201);
    }

    public function destroy(Request $request, string $ref, string $id): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $row = ctype_digit($id) ? ProjectOrigin::query()->where('project_id', $project->id)->find((int) $id) : null;

        if ($row === null) {
            return $this->error(404, 'origin_not_found', 'No such origin.');
        }

        $row->delete();

        $this->applied($request, $project, 'origin.remove');

        return response()->json(['data' => $this->present($row)]);
    }

    private function portIsValid(string $origin): bool
    {
        if (preg_match('/:([0-9]{1,5})$/', $origin, $m) !== 1) {
            return true;
        }

        return (int) $m[1] >= 1 && (int) $m[1] <= 65535;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ProjectOrigin $origin): array
    {
        return [
            'id' => $origin->id,
            'kind' => $origin->kind,
            'origin' => $origin->origin,
            'created_at' => $origin->created_at?->toIso8601String(),
        ];
    }
}
