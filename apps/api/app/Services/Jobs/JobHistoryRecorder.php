<?php

declare(strict_types=1);

namespace App\Services\Jobs;

use App\Models\JobStatus;
use App\Traits\Trackable;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Carbon;
use SupabaseLaravel\Rls\RlsManager;
use Throwable;

/**
 * Writes the history of every queued job into job_statuses, from the queue
 * events (JobQueued, JobProcessing, JobProcessed, JobExceptionOccurred,
 * JobFailed): queue, connection, attempts, duration, error and a summary of
 * the payload. One row per queue job, keyed by its uuid.
 *
 * A Trackable job (App\Traits\Trackable) creates its own row before it is
 * dispatched, to publish its progress: that row is reused (linked by uuid)
 * instead of a second one. The serialized command is unserialized for that
 * link only, and only for Trackable classes: the queue worker is about to
 * unserialize it anyway.
 *
 * The payload summary never contains the serialized command (models,
 * secrets): display name, class, tries, timeout, backoff, tags.
 *
 * Every write runs under the service role when an RLS context is applied
 * (a job dispatched under the `rls` middleware or inside Rls::asUser() runs
 * as `authenticated`, SELECT-only on job_statuses) and inside a savepoint:
 * a failed INSERT or UPDATE is rolled back to that savepoint and never
 * leaves the enclosing PostgreSQL transaction aborted (25P02) for the rest
 * of the request. See write().
 */
final class JobHistoryRecorder
{
    /** @var array<string, float> uuid => microtime of the processing start */
    private array $startedAt = [];

    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly RlsManager $rls,
    ) {}

    public function queued(JobQueued $event): void
    {
        $this->write(fn () => $this->recordQueued($event));
    }

    public function processing(JobProcessing $event): void
    {
        $this->write(fn () => $this->recordProcessing($event));
    }

    public function processed(JobProcessed $event): void
    {
        $this->finish($event->job, JobStatus::STATUS_FINISHED, null);
    }

    public function exceptionOccurred(JobExceptionOccurred $event): void
    {
        $job = $event->job;
        $maxTries = $job->maxTries();
        $failed = $job->hasFailed() || ($maxTries !== null && $job->attempts() >= $maxTries && $job->retryUntil() === null);

        $this->finish($job, $failed ? JobStatus::STATUS_FAILED : JobStatus::STATUS_RETRYING, $event->exception);
    }

    public function failed(JobFailed $event): void
    {
        $this->finish($event->job, JobStatus::STATUS_FAILED, $event->exception);
    }

    /**
     * Service role when a context is active (Rls::asService() nests its own
     * savepoint and re-applies the outer role afterwards), otherwise the
     * connection's transaction(): a savepoint inside an open transaction, a
     * plain transaction outside one.
     */
    private function write(Closure $record): void
    {
        if ($this->rls->active()) {
            $this->rls->asService($record);

            return;
        }

        $this->connections->connection()->transaction($record);
    }

    private function recordQueued(JobQueued $event): void
    {
        $payload = $event->payload();
        $uuid = $this->uuid($payload);

        if ($uuid === null) {
            return;
        }

        $row = $this->rowForQueued($uuid, $event->job);
        $row->fill([
            'uuid' => $uuid,
            'job_id' => $event->id === null ? $row->job_id : (string) $event->id,
            'type' => $row->type ?: $this->className($payload),
            'queue' => $event->queue ?? $row->queue ?? 'default',
            'connection' => $event->connectionName,
            'status' => $row->exists && $row->status !== null ? $row->status : JobStatus::STATUS_QUEUED,
            'payload' => $this->summary($payload),
        ]);

        if ($row->user_id === null) {
            $row->user_id = $this->userId($event->job);
        }

        $row->save();
    }

    private function recordProcessing(JobProcessing $event): void
    {
        $job = $event->job;
        $uuid = $job->uuid();
        $payload = $job->payload();

        if ($uuid === null) {
            return;
        }

        $this->startedAt[$uuid] = microtime(true);

        $row = $this->rowForJob($uuid, $job, $payload);
        $row->fill([
            'uuid' => $uuid,
            'job_id' => (string) $job->getJobId(),
            'type' => $row->type ?: $this->className($payload),
            'queue' => $job->getQueue() ?? $row->queue ?? 'default',
            'connection' => $job->getConnectionName(),
            'status' => JobStatus::STATUS_EXECUTING,
            'attempts' => $job->attempts(),
            'started_at' => Carbon::now(),
            'finished_at' => null,
            'error' => null,
            'payload' => $row->payload ?? $this->summary($payload),
        ]);
        $row->save();
    }

    private function finish(Job $job, string $status, ?Throwable $exception): void
    {
        if ($job->uuid() === null) {
            return;
        }

        $this->write(fn () => $this->recordFinish($job, $status, $exception));
    }

    private function recordFinish(Job $job, string $status, ?Throwable $exception): void
    {
        $uuid = (string) $job->uuid();
        $row = $this->rowForJob($uuid, $job, $job->payload());
        $now = Carbon::now();
        $started = $this->startedAt[$uuid] ?? null;
        unset($this->startedAt[$uuid]);

        $row->fill([
            'uuid' => $uuid,
            'type' => $row->type ?: $this->className($job->payload()),
            'queue' => $job->getQueue() ?? $row->queue ?? 'default',
            'connection' => $job->getConnectionName(),
            'status' => $status,
            'attempts' => $job->attempts(),
            'finished_at' => $now,
            'duration_ms' => $started === null ? $row->duration_ms : (int) round((microtime(true) - $started) * 1000),
            'error' => $exception === null ? null : $this->describe($exception),
        ]);
        $row->save();
    }

    /**
     * Row of a job being dispatched: the Trackable row when the job carries
     * one, otherwise the row of the uuid (new when unknown).
     */
    private function rowForQueued(string $uuid, mixed $job): JobStatus
    {
        $linked = $this->trackableRow($job);

        if ($linked !== null) {
            return $linked;
        }

        return JobStatus::query()->firstOrNew(['uuid' => $uuid]);
    }

    /**
     * Row of a job on the worker: by uuid, then the Trackable row of the
     * unserialized command (sync driver, or a job queued before the uuid was
     * recorded), otherwise a new row.
     *
     * @param  array<string, mixed>  $payload
     */
    private function rowForJob(string $uuid, Job $job, array $payload): JobStatus
    {
        $row = JobStatus::query()->where('uuid', $uuid)->first();

        if ($row !== null) {
            return $row;
        }

        $class = $this->className($payload);
        $command = $payload['data']['command'] ?? null;

        if (is_string($command) && class_exists($class) && in_array(Trackable::class, class_uses_recursive($class), true)) {
            try {
                $linked = $this->trackableRow(unserialize($command));
            } catch (Throwable) {
                $linked = null;
            }

            if ($linked !== null) {
                return $linked;
            }
        }

        return new JobStatus;
    }

    private function trackableRow(mixed $job): ?JobStatus
    {
        if (! is_object($job) || ! method_exists($job, 'getJobStatusId')) {
            return null;
        }

        $id = $job->getJobStatusId();

        return $id === null ? null : JobStatus::query()->find($id);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function uuid(array $payload): ?string
    {
        $uuid = $payload['uuid'] ?? null;

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function className(array $payload): string
    {
        $class = $payload['data']['commandName'] ?? $payload['displayName'] ?? $payload['job'] ?? 'unknown';

        return is_string($class) ? $class : 'unknown';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function summary(array $payload): array
    {
        $summary = [
            'display_name' => $payload['displayName'] ?? null,
            'class' => $payload['data']['commandName'] ?? null,
            'max_tries' => $payload['maxTries'] ?? null,
            'max_exceptions' => $payload['maxExceptions'] ?? null,
            'timeout' => $payload['timeout'] ?? null,
            'backoff' => $payload['backoff'] ?? null,
            'retry_until' => $payload['retryUntil'] ?? null,
            'tags' => $payload['tags'] ?? null,
        ];

        return array_filter($summary, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Owner of the job, when it exposes its user (SimpleBackupJob::$user,
     * ProcessUserFiles...): the row then reaches the user's live job list.
     */
    private function userId(mixed $job): ?int
    {
        if (! is_object($job) || ! property_exists($job, 'user')) {
            return null;
        }

        try {
            $user = $job->user;
        } catch (Throwable) {
            return null;
        }

        if (! $user instanceof Authenticatable) {
            return null;
        }

        $id = $user->getAuthIdentifier();

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }

    private function describe(Throwable $exception): string
    {
        return mb_substr(get_class($exception).': '.$exception->getMessage(), 0, 4000);
    }
}
