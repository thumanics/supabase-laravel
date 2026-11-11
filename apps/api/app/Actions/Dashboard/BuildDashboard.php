<?php

declare(strict_types=1);

namespace App\Actions\Dashboard;

use App\Models\JobStatus;
use App\Models\User;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * What the administration dashboard shows: four key figures, the sign-ins
 * per day over the period (activity log, event `login`), the state of the
 * services and the latest activity.
 */
class BuildDashboard
{
    /** Days the "failed jobs" figure looks back, whatever the period. */
    public const FAILED_JOBS_DAYS = 7;

    public const RECENT_ACTIVITY = 8;

    public function __construct(
        private readonly ProbeServices $probes,
        private readonly ResourceRegistry $resources,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(int $days): array
    {
        return [
            'days' => $days,
            'stats' => [
                'users' => User::query()->count(),
                'exposed_tables' => count($this->resources->all()),
                'buckets' => Bucket::query()->count(),
                'objects' => StorageObject::query()->count(),
                'failed_jobs' => JobStatus::query()
                    ->where('status', JobStatus::STATUS_FAILED)
                    ->where('created_at', '>=', Carbon::today()->subDays(self::FAILED_JOBS_DAYS - 1))
                    ->count(),
            ],
            'logins' => $this->loginsPerDay($days),
            'services' => $this->probes->handle(),
            'recent_activity' => $this->recentActivity(),
        ];
    }

    /**
     * One entry per day of the period, oldest first, days without a
     * sign-in included.
     *
     * @return list<array{date: string, count: int}>
     */
    private function loginsPerDay(int $days): array
    {
        $from = Carbon::today()->subDays($days - 1);

        // Counted by the database: one row per day, whatever the traffic.
        $counts = [];
        $rows = Activity::query()
            ->where('event', 'login')
            ->where('created_at', '>=', $from)
            ->toBase()
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupByRaw('DATE(created_at)')
            ->get();

        foreach ($rows as $row) {
            $counts[Carbon::parse((string) $row->day)->toDateString()] = (int) $row->total;
        }

        $series = [];
        for ($offset = 0; $offset < $days; $offset++) {
            $day = $from->copy()->addDays($offset)->toDateString();
            $series[] = ['date' => $day, 'count' => $counts[$day] ?? 0];
        }

        return $series;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentActivity(): array
    {
        $rows = [];

        $activities = Activity::query()->with('causer')->latest()->limit(self::RECENT_ACTIVITY)->get();

        foreach ($activities as $activity) {
            $causer = $activity->causer;

            $rows[] = [
                'id' => $activity->id,
                'event' => $activity->event,
                'description' => $activity->description,
                'subject' => $activity->subject_type !== null ? class_basename($activity->subject_type) : null,
                'causer' => $causer instanceof User
                    ? (trim($causer->first_name.' '.$causer->last_name) ?: $causer->email)
                    : null,
                'created_at' => $activity->created_at?->toIso8601String(),
            ];
        }

        return $rows;
    }
}
