<?php

declare(strict_types=1);

namespace App\Actions\Jobs;

use App\Models\JobStatus;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The job history page of the administration: job_statuses filtered by
 * status, queue, connection, class, owner and period, newest first.
 */
final class FilterJobHistory
{
    /**
     * @param  array<string, mixed>  $filters  validated filters of ListJobHistoryRequest
     * @return LengthAwarePaginator<int, JobStatus>
     */
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        $query = JobStatus::query()->with('user:id,first_name,last_name,email')->orderByDesc('id');

        $this->apply($query, $filters);

        return $query->paginate($perPage);
    }

    /**
     * @param  Builder<JobStatus>  $query
     * @param  array<string, mixed>  $filters
     */
    private function apply(Builder $query, array $filters): void
    {
        if (isset($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        if (! empty($filters['failed_only'])) {
            $query->where('status', JobStatus::STATUS_FAILED);
        }

        foreach (['queue', 'connection'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, (string) $filters[$column]);
            }
        }

        if (isset($filters['type'])) {
            $like = '%'.addcslashes((string) $filters['type'], '%_\\').'%';
            $query->where('type', 'ilike', $like);
        }

        if (isset($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }

        if (isset($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse((string) $filters['from']));
        }

        if (isset($filters['to'])) {
            $query->where('created_at', '<=', Carbon::parse((string) $filters['to']));
        }
    }
}
