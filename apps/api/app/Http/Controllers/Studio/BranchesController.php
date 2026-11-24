<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Branches\BranchException;
use App\Branches\BranchManager;
use App\Http\Controllers\Controller;
use App\Models\DatabaseBranch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Studio > Branches: copies of the database to try a schema change on.
 *
 * - GET    /api/studio/branches                  the branches, and what creating one needs
 * - POST   /api/studio/branches                  create (schema only unless `with_data`)
 * - GET    /api/studio/branches/{name}/diff      what the branch changed, and the SQL of a merge
 * - POST   /api/studio/branches/{name}/merge     apply those schema changes to the main database
 * - DELETE /api/studio/branches/{name}           drop the database and the role of the branch
 *
 * Administrators only, never with a token (AccessTokenScopes::neverWithToken);
 * creating, merging and deleting need a recent authentication (auth.reauth).
 * A merge is switched off unless config branches.allow_merge (BRANCHES_MERGE)
 * and asks for the name of the branch again, for the fingerprint of the diff
 * that was read (`expected`: another diff is not merged) and for an agreement
 * to each kind of risk (`allow_destructive`, `allow_code`,
 * `allow_security_changes`). Every write is in the activity log; a merge that
 * opened something has an event of its own (`branch.merge_security_changes`).
 */
class BranchesController extends Controller
{
    public function __construct(private readonly BranchManager $branches) {}

    public function index(): JsonResponse
    {
        return new JsonResponse([
            'data' => $this->branches->list()->map(fn (DatabaseBranch $branch): array => $this->present($branch))->values(),
            'meta' => [
                'missing' => $this->branches->missing(),
                'max' => (int) config('branches.max'),
                'ttl_hours' => (int) config('branches.ttl_hours'),
                'mergeable' => (bool) config('branches.allow_merge'),
                'writable' => (bool) config('branches.allow_writes'),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'regex:'.BranchManager::NAME_PATTERN],
            'with_data' => ['sometimes', 'boolean'],
        ]);

        try {
            $branch = $this->branches->create((string) $input['name'], (bool) ($input['with_data'] ?? false), $this->actor($request));
        } catch (BranchException $e) {
            return $this->refuse($e);
        }

        $this->audit($request, 'branch.created', $branch, ['with_data' => $branch->with_data, 'strategy' => $branch->strategy]);

        return new JsonResponse(['data' => $this->present($branch)], 201);
    }

    public function diff(string $name): JsonResponse
    {
        try {
            $branch = $this->branches->findOrFail($name);
            $diff = $this->branches->diff($branch);
        } catch (BranchException $e) {
            return $this->refuse($e);
        }

        return new JsonResponse(['data' => [
            'branch' => $this->present($branch),
            'changes' => array_map(static fn (array $change): array => array_diff_key($change, ['phase' => true]), $diff['changes']),
            'migration' => $diff['migration'],
            'fingerprint' => $diff['fingerprint'],
            'destructive' => $diff['destructive'],
            'code' => $diff['code'],
            'security' => $diff['security'],
            'source_changed' => $diff['source_changed'],
        ]]);
    }

    public function merge(Request $request, string $name): JsonResponse
    {
        if (! (bool) config('branches.allow_merge')) {
            return new JsonResponse(['message' => __('studio.branch_merge_disabled'), 'code' => 'merge_disabled'], 403);
        }

        $input = $request->validate([
            'confirm' => ['required', 'string'],
            'expected' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'accept_source_changes' => ['sometimes', 'boolean'],
            'allow_destructive' => ['sometimes', 'boolean'],
            'allow_code' => ['sometimes', 'boolean'],
            'allow_security_changes' => ['sometimes', 'boolean'],
        ]);

        try {
            $branch = $this->branches->findOrFail($name);

            if ($input['confirm'] !== $branch->name) {
                return new JsonResponse(['message' => __('studio.branch_confirm'), 'code' => 'confirmation_required'], 422);
            }

            $result = $this->branches->merge(
                $branch,
                (string) $input['expected'],
                acceptSourceChanges: (bool) ($input['accept_source_changes'] ?? false),
                allowDestructive: (bool) ($input['allow_destructive'] ?? false),
                allowCode: (bool) ($input['allow_code'] ?? false),
                allowSecurity: (bool) ($input['allow_security_changes'] ?? false),
                requestedBy: $this->actor($request),
            );
        } catch (BranchException $e) {
            if (isset($branch)) {
                $this->audit($request, 'branch.merge_failed', $branch, ['error' => Str::limit($e->getMessage(), 300)]);
            }

            return $this->refuse($e);
        }

        $this->audit($request, 'branch.merged', $branch, [
            'statement' => Str::limit(implode('; ', $result['statements']), 2000),
            'statements' => count($result['statements']),
            'backup' => $result['backup'],
        ]);

        if ($result['security'] !== []) {
            $this->audit($request, 'branch.merge_security_changes', $branch, [
                'changes' => array_slice($result['security'], 0, 100),
                'count' => count($result['security']),
            ]);
        }

        return new JsonResponse(['data' => ['statements' => $result['statements'], 'backup' => $result['backup'], 'branch' => $this->present($branch->refresh())]]);
    }

    public function destroy(Request $request, string $name): JsonResponse
    {
        try {
            $branch = $this->branches->findOrFail($name);
            $this->branches->delete($branch, $this->actor($request));
        } catch (BranchException $e) {
            return $this->refuse($e);
        }

        $this->audit($request, 'branch.deleted', $branch);

        return new JsonResponse(null, 204);
    }

    /**
     * Never the database, the role or the password of the branch.
     *
     * @return array<string, mixed>
     */
    private function present(DatabaseBranch $branch): array
    {
        return [
            'name' => $branch->name,
            'status' => $branch->status,
            'with_data' => $branch->with_data,
            'strategy' => $branch->strategy,
            'created_by' => $branch->created_by,
            'error' => $branch->error,
            'expired' => $branch->expired(),
            'expires_at' => $branch->expires_at?->toIso8601String(),
            'merged_at' => $branch->merged_at?->toIso8601String(),
            'created_at' => $branch->created_at?->toIso8601String(),
        ];
    }

    private function refuse(BranchException $e): JsonResponse
    {
        return new JsonResponse(['message' => $e->getMessage(), 'code' => $e->reason], $e->status);
    }

    private function actor(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : (string) ($user->email ?? $user->getAuthIdentifier());
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function audit(Request $request, string $event, DatabaseBranch $branch, array $properties = []): void
    {
        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties(['branch' => $branch->name, 'ip' => $request->ip()] + $properties)
            ->log('studio branches');
    }
}
