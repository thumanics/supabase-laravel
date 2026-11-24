<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Http\Middleware\AuthenticatePlatform;
use App\Jobs\Platform\RunProjectBackup;
use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectApiKey;
use App\Models\Platform\ProjectOperation;
use App\Models\Platform\ProjectUsageDaily;
use App\Platform\Backup\ProjectBackups;
use App\Platform\PlatformLimits;
use App\Platform\ProjectAdministrators;
use App\Platform\ProjectApiKeys;
use App\Platform\Provisioning\ProvisioningException;
use App\Platform\Usage\ProjectUsageCollector;
use App\Projects\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Throwable;

/**
 * What the console manages on one project besides its life cycle: API keys,
 * administrators, limits, usage, backups and the journal of its operations.
 */
class ProjectAdminController extends PlatformController
{
    public function operations(string $ref): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $rows = ProjectOperation::query()->where('project_id', $project->id)->orderByDesc('id')->limit(50)->get();

        return response()->json(['data' => $rows->map(fn (ProjectOperation $o): array => $this->presentOperation($o, $project->ref))->all()]);
    }

    public function keys(string $ref): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $rows = ProjectApiKey::query()->where('project_id', $project->id)->orderByDesc('id')->get();

        return response()->json(['data' => $rows->map(fn (ProjectApiKey $k): array => $this->presentKey($k))->all()]);
    }

    /** The clear key is in this answer and nowhere else, ever. */
    public function storeKey(Request $request, string $ref, ProjectApiKeys $keys): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $input = $this->validated($request, [
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['required', 'string', 'in:publishable,secret'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);

        if ($input instanceof JsonResponse) {
            return $input;
        }

        [$record, $key] = $keys->create(
            $project->id,
            (string) $input['kind'],
            (string) $input['name'],
            isset($input['expires_at']) ? Carbon::parse((string) $input['expires_at']) : null,
        );

        $this->applied($request, $project, 'key_create');

        return response()->json(['data' => $this->presentKey($record) + ['key' => $key]], 201);
    }

    /**
     * An administrator of the project (a user with the admin role in its
     * database). The password is in this answer and nowhere else, ever.
     */
    public function storeAdmin(Request $request, string $ref, ProjectAdministrators $administrators): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $input = $this->validated($request, [
            'email' => ['required', 'string', 'email', 'max:255'],
            'name' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        if ($input instanceof JsonResponse) {
            return $input;
        }

        $email = ProjectAdministrators::normalizeEmail((string) $input['email']);

        try {
            $password = $administrators->create($project, $email, isset($input['name']) ? (string) $input['name'] : null);
        } catch (ProvisioningException $e) {
            $status = ['invalid_email' => 422, 'project_limit_reached' => 403][$e->reason] ?? 409;

            return $this->error($status, $e->reason, $e->getMessage());
        }

        $this->applied($request, $project, 'admin_create');

        return response()->json(['data' => ['email' => $email, 'password' => $password]], 201);
    }

    public function revokeKey(Request $request, string $ref, string $id, ProjectApiKeys $keys): JsonResponse
    {
        $project = $this->project($ref);
        $key = $project === null || ! ctype_digit($id) || strlen($id) > 18
            ? null
            : ProjectApiKey::query()->where('project_id', $project->id)->find((int) $id);

        if ($project === null || $key === null) {
            return $this->error(404, 'key_not_found', 'No such key.');
        }

        $keys->revoke($key);
        $this->applied($request, $project, 'key_revoke');

        return response()->json(['data' => $this->presentKey($key->refresh())]);
    }

    public function limits(string $ref, PlatformLimits $limits): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        return response()->json(['data' => $this->presentLimits($project, $limits)]);
    }

    /**
     * `limits`: the keys this project overrides (a key left out follows the
     * defaults of the installation, a key set to null lifts the limit).
     */
    public function updateLimits(Request $request, string $ref, PlatformLimits $limits): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $input = $request->json()->all();

        if (! array_key_exists('limits', $input) || ! (is_array($input['limits']) || $input['limits'] === null)) {
            return $this->error(422, 'validation_failed', 'limits must be an object or null.');
        }

        try {
            $own = $input['limits'] === null ? null : $limits->validate($input['limits']);
        } catch (InvalidArgumentException $e) {
            return $this->error(422, 'validation_failed', $e->getMessage());
        }

        $project->forceFill(['limits' => $own === [] ? null : $own])->save();
        $this->applied($request, $project, 'limits');
        $this->syncUserGuard($project);

        return response()->json(['data' => $this->presentLimits($project, $limits)]);
    }

    public function usage(Request $request, string $ref, PlatformLimits $limits): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $days = min(366, max(1, (int) $request->query('days', '30')));
        $rows = ProjectUsageDaily::query()
            ->where('project_id', $project->id)
            ->where('day', '>=', Carbon::now()->subDays($days)->toDateString())
            ->orderByDesc('day')
            ->get();

        return response()->json(['data' => [
            'limits' => $limits->effective($project),
            'days' => $rows->map(fn (ProjectUsageDaily $row): array => $this->presentUsage($row))->all(),
        ]]);
    }

    public function backups(string $ref, ProjectBackups $backups): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        return response()->json(['data' => $backups->archives($project)]);
    }

    /** Queued: the backup shows up in the operations of the project. */
    public function storeBackup(Request $request, string $ref): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        if (! in_array($project->status, [Project::STATUS_ACTIVE, Project::STATUS_SUSPENDED, Project::STATUS_DELETING], true)) {
            return $this->error(409, 'invalid_transition', 'This project has no database to back up.');
        }

        $queue = config('projects.provisioning.queue');
        RunProjectBackup::dispatch($project->id, $this->requester($request))->onQueue(is_string($queue) && $queue !== '' ? $queue : null);

        return response()->json(['data' => ['queued' => true]], 202);
    }

    /**
     * `X-Project-Ref`: the project a signed-in administrator names, read
     * live from inside that project (its own database), with what the
     * registry knows about it.
     */
    public function current(Request $request, PlatformLimits $limits, ProjectUsageCollector $collector): JsonResponse
    {
        $project = AuthenticatePlatform::projectOf($request);

        if ($project === null) {
            return $this->error(400, 'project_header_required', 'Name the project with the X-Project-Ref header.');
        }

        $live = null;

        if ($project->status === Project::STATUS_ACTIVE) {
            try {
                $live = $collector->measure($project, Carbon::now());
            } catch (Throwable $e) {
                report($e);
            }
        }

        return response()->json(['data' => [
            'ref' => $project->ref,
            'name' => $project->name,
            'status' => $project->status,
            'limits' => $limits->effective($project),
            'live' => $live,
            'over_limits' => $live === null ? [] : $limits->exceeded($limits->effective($project), $live),
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentKey(ProjectApiKey $key): array
    {
        return [
            'id' => $key->id,
            'name' => $key->name,
            'kind' => $key->kind,
            'prefix' => $key->prefix,
            'last_used_at' => $key->last_used_at?->toIso8601String(),
            'expires_at' => $key->expires_at?->toIso8601String(),
            'revoked_at' => $key->revoked_at?->toIso8601String(),
            'created_at' => $key->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentLimits(PlatformProject $project, PlatformLimits $limits): array
    {
        return [
            'effective' => $limits->effective($project),
            'own' => $project->limits,
            'defaults' => $limits->defaults(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentUsage(ProjectUsageDaily $row): array
    {
        return [
            'day' => $row->day->toDateString(),
            'db_bytes' => $row->db_bytes,
            'storage_bytes' => $row->storage_bytes,
            'api_requests' => $row->api_requests,
            'realtime_messages' => $row->realtime_messages,
            'active_users' => $row->active_users,
            'users' => $row->users,
            'over_limits' => (array) $row->over_limits,
        ];
    }
}
