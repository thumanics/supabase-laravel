<?php

declare(strict_types=1);

namespace App\Projects\Queue;

use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Psr\Log\LoggerInterface;

/**
 * Queued jobs and projects (registry mode only; in single mode nothing is
 * added to a payload and nothing is read).
 *
 * - payload(): a job pushed while a project is entered carries its reference
 *   (`project_ref`); a job of the platform itself is marked `platform_job`.
 * - processing(): the worker enters the project of the job before it runs it.
 *   A job is never run in another project: when its project cannot be served
 *   an exception stops it (the only thing both the worker and the sync queue
 *   honour). Suspended or being created: the project is entered all the
 *   same, so the worker releases the job with its backoff and fails it once
 *   its tries are spent INSIDE the project. Being deleted: failed at once,
 *   inside the project too. Unknown, purged, never built, or without a
 *   reference when one is required: deleted and logged, nothing of it is
 *   handled in the installation.
 * - attempted(): fired by the worker in a `finally`, after the `failed()`
 *   handler of the job: the project is left, also when the job threw.
 */
class ProjectJobContext
{
    public const PAYLOAD_REF = 'project_ref';

    public const PAYLOAD_PLATFORM = 'platform_job';

    /** @var array<int, true> jobs (spl_object_id) whose project was entered */
    private array $entered = [];

    /** @var array<int, true> jobs (spl_object_id) dropped outside any project */
    private array $discarded = [];

    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectRegistry $registry,
        private readonly Config $config,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * What Queue::createPayloadUsing adds to a payload.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function payload(array $payload): array
    {
        if (! $this->context->isRegistry()) {
            return [];
        }

        $extra = [];

        if ($this->context->depth() > 0) {
            $extra[self::PAYLOAD_REF] = $this->context->current()->ref;
        }

        // At this point the framework still holds the job itself there (its class name comes later).
        $job = $payload['data']['commandName'] ?? null;

        if ($job instanceof PlatformJob || (is_string($job) && is_a($job, PlatformJob::class, true))) {
            $extra[self::PAYLOAD_PLATFORM] = true;
        }

        return $extra;
    }

    /**
     * Idempotent for a job: every listener that needs the project (the job
     * history) calls it first, whatever the order of registration.
     */
    public function processing(JobProcessing $event): void
    {
        if (! $this->context->isRegistry()) {
            return;
        }

        $job = $event->job;
        $id = spl_object_id($job);

        if (isset($this->entered[$id])) {
            return;
        }

        $payload = $job->payload();
        $ref = $payload[self::PAYLOAD_REF] ?? null;

        if ($ref === null) {
            if ((bool) $this->config->get('projects.queue.require_ref', false) && ($payload[self::PAYLOAD_PLATFORM] ?? false) !== true) {
                throw $this->discard($job, new ProjectUnavailableException('no project reference'));
            }

            // Runs in the context the worker is in: the installation.
            return;
        }

        // A registry that cannot be read throws: the worker releases the job.
        $project = is_string($ref) ? $this->registry->findByRef($ref) : null;

        // No database to fail in (unknown, purged, never built): nothing of
        // the job is handled in the installation.
        if ($project === null || in_array($project->status, [Project::STATUS_DELETED, Project::STATUS_FAILED], true)) {
            throw $this->discard($job, new ProjectUnavailableException('project gone', is_string($ref) ? $ref : null));
        }

        // From here on the job is handled inside its project, also when it
        // is refused: its failed() handler, the models it unserializes and
        // its `failed_jobs` row stay in the database of that project.
        $this->context->enter($project);
        $this->entered[$id] = true;

        if ($project->status === Project::STATUS_DELETING) {
            $exception = new ProjectUnavailableException('project gone', $project->ref);
            $job->fail($exception);

            throw $exception;
        }

        if (! $project->isActive()) {
            throw new ProjectUnavailableException('project '.$project->status, $project->ref);
        }
    }

    /** Was the job dropped without a project to handle it in? */
    public function discarded(Job $job): bool
    {
        return isset($this->discarded[spl_object_id($job)]);
    }

    public function attempted(JobAttempted $event): void
    {
        $id = spl_object_id($event->job);

        unset($this->discarded[$id]);

        if (isset($this->entered[$id])) {
            unset($this->entered[$id]);
            $this->context->leave();
        }
    }

    /**
     * Deletes the job and marks it failed without running anything of it: no
     * failed() handler, no JobFailed event, no `failed_jobs` row, since all
     * of them would be handled in the installation. What is logged never
     * holds the payload.
     */
    private function discard(Job $job, ProjectUnavailableException $exception): ProjectUnavailableException
    {
        $payload = $job->payload();
        $ref = $payload[self::PAYLOAD_REF] ?? null;
        $class = $payload['displayName'] ?? null;

        $this->discarded[spl_object_id($job)] = true;
        $job->delete();
        $job->markAsFailed();

        $this->log->warning('projects: job discarded, no project to run it in', [
            'uuid' => $job->uuid(),
            'project_ref' => is_scalar($ref) ? mb_substr((string) $ref, 0, 64) : null,
            'job' => is_string($class) ? mb_substr($class, 0, 255) : null,
            'reason' => $exception->getMessage(),
        ]);

        return $exception;
    }
}
