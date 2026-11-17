<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\RestoreDatabaseRequest;
use App\Http\Requests\Studio\StoreBackupRemoteRequest;
use App\Http\Requests\Studio\UpdateBackupRemoteRequest;
use App\Services\Studio\DatabaseBackups;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use SupabaseLaravel\Rest\Replica\ReadReplica;

/**
 * Studio > Database: what an administrator asks of the backup companion of
 * the database stack.
 *
 * - GET    /api/studio/database/remotes           the remote (S3) storages
 * - POST   /api/studio/database/remotes           add one (eight at most)
 * - PUT    /api/studio/database/remotes/{remote}  change one
 * - DELETE /api/studio/database/remotes/{remote}  remove one, its credentials with it
 * - POST   /api/studio/database/restore           restore to a point in time
 *
 * Nothing is done here but writing rows (see DatabaseBackups): the
 * companion picks them up, runs pgBackRest and writes the outcome back,
 * which GET /api/studio/database/status then shows. Every write needs a
 * recent authentication (route middleware `auth.reauth`) and is written to
 * the activity log, without the secret.
 */
class DatabaseBackupController extends Controller
{
    public function __construct(private readonly DatabaseBackups $backups) {}

    public function remotes(): JsonResponse
    {
        return new JsonResponse(['data' => $this->backups->remotes()]);
    }

    public function storeRemote(StoreBackupRemoteRequest $request): JsonResponse
    {
        if (! $this->backups->keyConfigured()) {
            return new JsonResponse(['message' => __('studio.backup_remote_key_missing')], 422);
        }

        $settings = $request->settings();
        $created = $this->backups->createRemote($settings, (string) $request->secret(), $request->user()?->getAuthIdentifier());

        if ($created === null) {
            return new JsonResponse(['message' => __('studio.backup_remote_limit', ['max' => count(DatabaseBackups::REMOTE_KEYS)])], 422);
        }

        activity('studio')
            ->causedBy($request->user())
            ->event('database.remote.created')
            ->withProperties(['remote' => $created['id'], 'repo_key' => $created['repo_key'], 'settings' => $settings, 'ip' => $request->ip()])
            ->log('studio database');

        return new JsonResponse(['data' => $created], 201);
    }

    public function updateRemote(UpdateBackupRemoteRequest $request, int $remote): JsonResponse
    {
        if (! $this->backups->keyConfigured()) {
            return new JsonResponse(['message' => __('studio.backup_remote_key_missing')], 422);
        }

        $settings = $request->settings();
        $secret = $request->secret();
        $updated = $this->backups->updateRemote($remote, $settings, $secret, $request->user()?->getAuthIdentifier());

        abort_if($updated === null, 404);

        activity('studio')
            ->causedBy($request->user())
            ->event('database.remote.updated')
            ->withProperties(['remote' => $remote, 'settings' => $settings, 'secret_changed' => $secret !== null, 'ip' => $request->ip()])
            ->log('studio database');

        return new JsonResponse(['data' => $updated]);
    }

    public function destroyRemote(Request $request, int $remote): Response
    {
        $removed = $this->backups->deleteRemote($remote);

        abort_if($removed === null, 404);

        activity('studio')
            ->causedBy($request->user())
            ->event('database.remote.removed')
            ->withProperties(['remote' => $remote, 'name' => $removed['name'], 'repo_key' => $removed['repo_key'], 'ip' => $request->ip()])
            ->log('studio database');

        return response()->noContent();
    }

    public function restore(RestoreDatabaseRequest $request): JsonResponse
    {
        $created = $this->backups->requestRestore((string) Str::uuid(), $request->target(), $request->user()?->getAuthIdentifier());

        if ($created === null) {
            return new JsonResponse(['message' => __('studio.database_restore_running')], 409);
        }

        // The replica keeps the rows the restore removes until it has been
        // rebuilt (a few minutes): the Data API reads from the primary meanwhile.
        app(ReadReplica::class)->pause(900);

        activity('studio')
            ->causedBy($request->user())
            ->event('database.restore.requested')
            ->withProperties(['request' => $created['id'], 'target' => $created['target'], 'ip' => $request->ip()])
            ->log('studio database');

        return new JsonResponse(['data' => $created], 201);
    }
}
