<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\RestoreDatabaseRequest;
use App\Http\Requests\Studio\UpdateBackupRemoteRequest;
use App\Services\Studio\DatabaseBackups;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use SupabaseLaravel\Rest\Replica\ReadReplica;

/**
 * Studio > Database: what an administrator asks of the backup companion of
 * the database stack.
 *
 * - PUT    /api/studio/database/remote    the S3-compatible repository
 * - DELETE /api/studio/database/remote    switch it off, forget its credentials
 * - POST   /api/studio/database/restore   restore to a point in time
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

    public function updateRemote(UpdateBackupRemoteRequest $request): JsonResponse
    {
        if (! $this->backups->keyConfigured()) {
            return new JsonResponse(['message' => __('studio.backup_remote_key_missing')], 422);
        }

        $settings = $request->settings();
        $secret = $request->secret();

        $this->backups->saveRemote($settings, $secret, $request->user()?->getAuthIdentifier());

        activity('studio')
            ->causedBy($request->user())
            ->event('database.remote.updated')
            ->withProperties(['settings' => $settings, 'secret_changed' => $secret !== null, 'ip' => $request->ip()])
            ->log('studio database');

        return new JsonResponse(['data' => $this->backups->remote()]);
    }

    public function destroyRemote(Request $request): JsonResponse
    {
        $this->backups->removeRemote($request->user()?->getAuthIdentifier());

        activity('studio')
            ->causedBy($request->user())
            ->event('database.remote.removed')
            ->withProperties(['ip' => $request->ip()])
            ->log('studio database');

        return new JsonResponse(['data' => $this->backups->remote()]);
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
