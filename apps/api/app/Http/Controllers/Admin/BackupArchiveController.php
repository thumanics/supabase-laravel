<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Backups\BackupDownloadGrants;
use App\Actions\Backups\ListBackupArchives;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BackupArchiveRequest;
use App\Http\Resources\BackupArchiveResource;
use App\Jobs\SimpleBackupJob;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The archives of the backup disk, for the Studio "Backups" screen: list,
 * temporary signed download link (single use, issued to one administrator),
 * download. Restoring stays a console
 * operation (`php artisan backup:restore`, docs/RESTAURATION.md).
 */
class BackupArchiveController extends Controller
{
    /** Lifetime of a download link, in minutes. */
    public const LINK_MINUTES = 1;

    public function index(BackupArchiveRequest $request, ListBackupArchives $archives): JsonResponse
    {
        return BackupArchiveResource::collection($archives->handle())
            ->additional(['meta' => [
                'disk' => $archives->diskName(),
                'running' => Cache::has(SimpleBackupJob::CACHE_KEY_JOB_RUNNING_ID),
                'schedule' => [
                    'enabled' => (bool) config('backup.schedule.enabled'),
                    'run_at' => (string) config('backup.schedule.run_at', '02:00'),
                    'clean_at' => (string) config('backup.schedule.clean_at', '01:30'),
                    'only_db' => (bool) config('backup.schedule.only_db'),
                    'timezone' => (string) config('app.timezone', 'UTC'),
                ],
                'retention' => [
                    'keep_all_days' => (int) config('backup.cleanup.default_strategy.keep_all_backups_for_days'),
                    'keep_daily_days' => (int) config('backup.cleanup.default_strategy.keep_daily_backups_for_days'),
                    'keep_weekly_weeks' => (int) config('backup.cleanup.default_strategy.keep_weekly_backups_for_weeks'),
                    'keep_monthly_months' => (int) config('backup.cleanup.default_strategy.keep_monthly_backups_for_months'),
                    'keep_yearly_years' => (int) config('backup.cleanup.default_strategy.keep_yearly_backups_for_years'),
                ],
                'restore' => ['doc' => 'docs/RESTAURATION.md', 'command' => 'php artisan backup:restore latest'],
            ]])
            ->response();
    }

    /**
     * A link to `download`, signed and valid for LINK_MINUTES: the browser
     * follows it without the session, so it is issued to administrators
     * only, names an archive of the listing and carries a grant that works
     * once, for the administrator who asked for it (BackupDownloadGrants).
     */
    public function link(BackupArchiveRequest $request, string $name, ListBackupArchives $archives, BackupDownloadGrants $grants): JsonResponse
    {
        abort_if($archives->path($name) === null, 404, 'Backup archive not found.');

        $expires = now()->addMinutes(self::LINK_MINUTES);
        $userId = $request->user()?->getAuthIdentifier();

        abort_if(! is_int($userId) && ! is_string($userId), 403);

        $grant = $grants->issue($name, $userId, self::LINK_MINUTES * 60);

        Log::info('Backup download link issued.', ['archive' => $name, 'user_id' => $userId]);

        return new JsonResponse(['data' => [
            'name' => $name,
            'url' => URL::temporarySignedRoute('backup.archives.download', $expires, ['name' => $name, 'grant' => $grant]),
            'expires_at' => $expires->toIso8601String(),
        ]]);
    }

    /**
     * Reached through the signed link only (`signed` middleware). The grant
     * of the link is consumed here: a second request gets a 404, and the
     * administrator it was issued to must still be one (not demoted, not
     * blocked) at the moment of the download.
     */
    public function download(Request $request, string $name, ListBackupArchives $archives, BackupDownloadGrants $grants): StreamedResponse
    {
        $userId = $grants->redeem((string) $request->query('grant', ''), $name);

        abort_if($userId === null, 404, 'This download link was already used or is unknown.');

        $user = User::query()->find($userId);

        abort_if(! $user instanceof User || $user->is_blocked || ! $user->hasRole('admin'), 403);

        $path = $archives->path($name);

        abort_if($path === null, 404, 'Backup archive not found.');

        Log::info('Backup archive downloaded.', ['archive' => $name, 'user_id' => $userId, 'ip' => $request->ip()]);

        return $archives->disk()->download($path, $name, ['Content-Type' => 'application/zip']);
    }
}
