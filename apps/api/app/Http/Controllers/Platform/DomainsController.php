<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Models\Platform\ProjectDomain;
use App\Projects\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DomainsController extends PlatformController
{
    /** Lowercase host name of at least two labels, the last one not numeric. */
    public const HOST_PATTERN = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?!\d+$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    public function index(string $ref): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $rows = ProjectDomain::query()->where('project_id', $project->id)->orderBy('id')->get();

        return response()->json(['data' => $rows->map(fn (ProjectDomain $d): array => $this->present($d))->all()]);
    }

    public function store(Request $request, string $ref): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $input = $this->validated($request, [
            'host' => ['required', 'string', 'regex:'.self::HOST_PATTERN],
            'kind' => ['sometimes', 'string', 'in:platform,custom'],
            'is_primary' => ['sometimes', 'boolean'],
        ]);

        if ($input instanceof JsonResponse) {
            return $input;
        }

        $host = (string) $input['host'];

        if ($host === strtolower(trim((string) config('projects.console_host')))) {
            return $this->error(422, 'host_reserved', 'This host is the platform console.');
        }

        if (ProjectDomain::query()->where('host', $host)->exists()) {
            return $this->error(409, 'host_taken', 'This host already belongs to a project.');
        }

        $hasPrimary = ProjectDomain::query()->where('project_id', $project->id)->where('is_primary', true)->exists();
        $primary = (bool) ($input['is_primary'] ?? false) || ! $hasPrimary;

        if ($primary) {
            ProjectDomain::query()->where('project_id', $project->id)->update(['is_primary' => false]);
        }

        $domain = ProjectDomain::query()->create([
            'project_id' => $project->id,
            'host' => $host,
            'kind' => (string) ($input['kind'] ?? 'custom'),
            'is_primary' => $primary,
        ]);

        $this->applied($request, $project, 'domain.add', [$host]);

        return response()->json(['data' => $this->present($domain)], 201);
    }

    public function destroy(Request $request, string $ref, string $id): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $domain = ctype_digit($id) ? ProjectDomain::query()->where('project_id', $project->id)->find((int) $id) : null;

        if ($domain === null) {
            return $this->error(404, 'domain_not_found', 'No such domain.');
        }

        if ($domain->is_primary && $project->status === Project::STATUS_ACTIVE) {
            $others = ProjectDomain::query()->where('project_id', $project->id)->where('is_primary', true)->whereKeyNot($domain->id)->exists();

            if (! $others) {
                return $this->error(409, 'last_primary_domain', 'The last primary domain of an active project cannot be removed.');
            }
        }

        $domain->delete();

        $this->applied($request, $project, 'domain.remove', [$domain->host]);

        return response()->json(['data' => $this->present($domain)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ProjectDomain $domain): array
    {
        return [
            'id' => $domain->id,
            'host' => $domain->host,
            'kind' => $domain->kind,
            'is_primary' => (bool) $domain->is_primary,
            'verified_at' => $domain->verified_at?->toIso8601String(),
            'created_at' => $domain->created_at?->toIso8601String(),
        ];
    }
}
