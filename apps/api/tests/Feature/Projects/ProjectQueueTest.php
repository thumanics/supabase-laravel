<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Listeners\RecordJobHistory;
use App\Models\JobStatus;
use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use App\Projects\Queue\ProjectJobContext;
use App\Projects\Queue\ProjectUnavailableException;
use App\Providers\ProjectsServiceProvider;
use ArrayObject;
use Closure;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use ReflectionFunction;
use Tests\Feature\Projects\Support\PlatformProbeJob;
use Tests\Feature\Projects\Support\ProbeJob;
use Tests\TestCase;
use Throwable;

/**
 * Queued jobs and projects, through the real worker (Worker::process) and the
 * real payload hook. The registry is replaced by three projects built by
 * hand, each with a database of its own name (which does not exist: nothing
 * is queried). No RefreshDatabase: a switch purges the connection.
 */
class ProjectQueueTest extends TestCase
{
    private const A = 'aaaaaaaaaaaaaaaaaaaa';

    private const B = 'bbbbbbbbbbbbbbbbbbbb';

    private const SUSPENDED = 'ssssssssssssssssssss';

    private const DELETING = 'dddddddddddddddddddd';

    private const PROVISIONING = 'pppppppppppppppppppp';

    /** Purged: its database is gone. */
    private const DELETED = 'eeeeeeeeeeeeeeeeeeee';

    /** Never built. */
    private const FAILED = 'ffffffffffffffffffff';

    /** Active, in the database of the tests: what it writes is really written. */
    private const HISTORY = 'hhhhhhhhhhhhhhhhhhhh';

    /** @var array<string, Project> */
    private array $projects = [];

    /** Last job status row before the test: the worker writes real rows (no transaction here). */
    private int $lastJobStatus = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lastJobStatus = (int) DB::table('job_statuses')->max('id');

        ProbeJob::$seen = [];
        ProbeJob::$failedIn = [];

        $base = $this->context()->base();

        $statuses = [
            self::A => 'active', self::B => 'active', self::SUSPENDED => 'suspended', self::DELETING => 'deleting',
            self::PROVISIONING => 'provisioning', self::DELETED => 'deleted', self::FAILED => 'failed', self::HISTORY => 'active',
        ];

        foreach ($statuses as $ref => $status) {
            $letter = $ref[0];
            $shared = $ref === self::HISTORY;
            $this->projects[$ref] = new Project(
                id: ord($letter),
                ref: $ref,
                name: 'Project '.$letter,
                status: $status,
                dbHost: $base->dbHost,
                dbPort: $base->dbPort,
                dbName: $shared ? $base->dbName : "project_{$letter}_does_not_exist",
                dbUsername: $base->dbUsername,
                dbPassword: $shared ? $base->dbPassword : 'secret-'.$letter,
                cachePrefix: "project_{$letter}_",
                issuer: "https://{$letter}.projects.test/auth/v1",
                corsOrigins: ["https://app-{$letter}.test"],
                domains: ["{$letter}.projects.test"],
            );
        }

        $projects = $this->projects;
        $this->app->instance(ProjectRegistry::class, new class($projects) extends ProjectRegistry
        {
            /** @param array<string, Project> $projects */
            public function __construct(private readonly array $projects) {}

            public function findByRef(string $ref): ?Project
            {
                return $this->projects[$ref] ?? null;
            }
        });
    }

    protected function tearDown(): void
    {
        while ($this->context()->depth() > 0) {
            $this->context()->leave();
        }

        // Nothing written by the jobs of this test is left to the next ones.
        DB::table('job_statuses')->where('id', '>', $this->lastJobStatus)->delete();

        parent::tearDown();
    }

    private function context(): ProjectContext
    {
        return $this->app->make(ProjectContext::class);
    }

    /**
     * The configuration, without the top level keys a leave() emptied (the
     * repository cannot remove a key: it sets it to null).
     *
     * @return array<string, mixed>
     */
    private function configuration(): array
    {
        return array_filter(config()->all(), static fn (mixed $value): bool => $value !== null);
    }

    /** The job as the queue stores it, pushed from where the test stands. */
    private function push(ProbeJob $job): SyncJob
    {
        $queue = $this->app->make('queue')->connection('sync');
        $payload = (fn (object $job): string => $this->createPayload($job, 'default'))->call($queue, $job);

        return new SyncJob($this->app, $payload, 'sync', 'default');
    }

    private function pushIn(string $ref, ProbeJob $job): SyncJob
    {
        return $this->context()->run($this->projects[$ref], fn (): SyncJob => $this->push($job));
    }

    /** The job as it would come back from the queue for a project whose state changed meanwhile. */
    private function pushFor(mixed $ref): SyncJob
    {
        $payload = json_decode($this->push(new ProbeJob)->getRawBody(), true);
        $payload['project_ref'] = $ref;

        return new SyncJob($this->app, (string) json_encode($payload), 'sync', 'default');
    }

    /**
     * Where the JobFailed listeners (the `failed_jobs` row of the worker
     * among them) run: the reference of the project current at that moment.
     *
     * @return ArrayObject<int, string>
     */
    private function recordWhereJobsFail(): ArrayObject
    {
        /** @var ArrayObject<int, string> $failedIn */
        $failedIn = new ArrayObject;

        Event::listen(JobFailed::class, function () use ($failedIn): void {
            $failedIn->append($this->context()->current()->ref.'@'.config('database.connections.'.config('database.default').'.database'));
        });

        return $failedIn;
    }

    /** One pass of the real worker over the job; what it threw, if anything. */
    private function work(SyncJob $job, int $tries = 3): ?Throwable
    {
        try {
            $this->app->make('queue.worker')->process('sync', $job, new WorkerOptions('default', 0, 128, 60, 3, $tries));
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }

    public function test_single_mode_adds_nothing_to_a_payload_and_runs_jobs_as_before(): void
    {
        $this->assertSame('single', config('projects.mode'));
        $before = $this->configuration();

        $job = $this->pushIn(self::A, new ProbeJob);

        $this->assertArrayNotHasKey('project_ref', $job->payload());
        $this->assertArrayNotHasKey('platform_job', $this->push(new PlatformProbeJob)->payload());
        $this->assertNull($this->work($job));
        $this->assertCount(1, ProbeJob::$seen);
        $this->assertSame($before['database']['connections'], config('database.connections'));
        $this->assertSame($before, $this->configuration());
        $this->assertSame(0, $this->context()->depth());
    }

    public function test_a_job_pushed_in_a_project_carries_its_ref_and_runs_inside_it(): void
    {
        config(['projects.mode' => 'registry']);
        $before = $this->configuration();
        $base = $this->context()->base();

        $job = $this->pushIn(self::A, new ProbeJob);
        $this->assertSame(self::A, $job->payload()['project_ref']);
        $this->assertSame(0, $this->context()->depth());

        // The worker stands in the installation.
        $this->assertNull($this->work($job));

        $this->assertSame([[
            'ref' => self::A,
            'depth' => 1,
            'database' => 'project_a_does_not_exist',
            'cache_prefix' => 'project_a_',
            'cors' => ['https://app-a.test'],
            'issuer' => 'https://a.projects.test/auth/v1',
        ]], ProbeJob::$seen);

        // Left afterwards: the installation, exactly as it was.
        $this->assertSame(0, $this->context()->depth());
        $this->assertSame($base->ref, $this->context()->current()->ref);
        $this->assertSame($before, $this->configuration());
        $this->assertSame($base->dbName, config('database.connections.'.config('database.default').'.database'));
    }

    public function test_the_project_is_left_when_the_job_throws_and_its_failed_handler_still_ran_inside(): void
    {
        config(['projects.mode' => 'registry']);
        $before = $this->configuration();

        $error = $this->work($this->pushIn(self::A, new ProbeJob(throws: true)), tries: 1);

        $this->assertSame('probe failure', $error?->getMessage());
        $this->assertSame(self::A, ProbeJob::$seen[0]['ref']);
        $this->assertSame([self::A], ProbeJob::$failedIn);
        $this->assertSame(0, $this->context()->depth());
        $this->assertSame($before, $this->configuration());

        // The next job of the same worker starts clean, in its own project.
        $this->assertNull($this->work($this->pushIn(self::B, new ProbeJob)));
        $this->assertSame(self::B, ProbeJob::$seen[1]['ref']);
        $this->assertSame('project_b_does_not_exist', ProbeJob::$seen[1]['database']);
        $this->assertSame(0, $this->context()->depth());
    }

    public function test_a_job_of_a_never_runs_in_b(): void
    {
        config(['projects.mode' => 'registry']);

        $job = $this->pushIn(self::A, new ProbeJob);

        // Even a worker that stands inside B runs it in A, then is back in B.
        $this->context()->run($this->projects[self::B], function () use ($job): void {
            $this->assertNull($this->work($job));
            $this->assertSame(self::B, $this->context()->current()->ref);
            $this->assertSame('project_b_does_not_exist', config('database.connections.'.config('database.default').'.database'));
            $this->assertSame(['https://app-b.test'], config('cors.allowed_origins'));
        });

        $this->assertSame([self::A], array_column(ProbeJob::$seen, 'ref'));
        $this->assertSame(['project_a_does_not_exist'], array_column(ProbeJob::$seen, 'database'));

        // A job pushed by a job of A (nested dispatch) is A's too.
        $nested = $this->context()->run($this->projects[self::A], fn (): SyncJob => $this->context()->run($this->projects[self::A], fn (): SyncJob => $this->push(new ProbeJob)));
        $this->assertSame(self::A, $nested->payload()['project_ref']);
    }

    public function test_a_suspended_project_has_its_job_released_then_failed_inside_it_never_run(): void
    {
        config(['projects.mode' => 'registry']);
        $before = $this->configuration();
        $failedIn = $this->recordWhereJobsFail();

        foreach ([self::SUSPENDED => 'project_s_does_not_exist', self::PROVISIONING => 'project_p_does_not_exist'] as $ref => $database) {
            ProbeJob::$failedIn = [];
            $failedIn->exchangeArray([]);

            // Pushed while the project was active.
            $job = $this->pushFor($ref);
            $error = $this->work($job, tries: 3);

            $this->assertInstanceOf(ProjectUnavailableException::class, $error);
            $this->assertStringNotContainsString('secret-', (string) $error?->getMessage());
            $this->assertTrue($job->isReleased(), 'released for a later try');
            $this->assertFalse($job->hasFailed());
            $this->assertSame([], ProbeJob::$failedIn);
            $this->assertSame(0, $this->context()->depth());

            // Tries spent: failed, still not run, and failed INSIDE its project
            // (failed() handler, JobFailed listeners, hence its failed_jobs row).
            $last = $this->pushFor($ref);
            $this->assertInstanceOf(ProjectUnavailableException::class, $this->work($last, tries: 1));
            $this->assertTrue($last->hasFailed());
            $this->assertSame([$ref], ProbeJob::$failedIn);
            $this->assertSame([$ref.'@'.$database], $failedIn->getArrayCopy());
            $this->assertSame([], ProbeJob::$seen);
            $this->assertSame(0, $this->context()->depth());
            $this->assertSame($before, $this->configuration());
        }
    }

    public function test_a_project_being_deleted_has_its_job_failed_at_once_inside_it_never_run(): void
    {
        config(['projects.mode' => 'registry']);
        $before = $this->configuration();
        $failedIn = $this->recordWhereJobsFail();

        $job = $this->pushFor(self::DELETING);

        $this->assertInstanceOf(ProjectUnavailableException::class, $this->work($job, tries: 5));
        $this->assertTrue($job->hasFailed());
        $this->assertFalse($job->isReleased());
        $this->assertSame([self::DELETING], ProbeJob::$failedIn);
        $this->assertSame([self::DELETING.'@project_d_does_not_exist'], $failedIn->getArrayCopy());
        $this->assertSame([], ProbeJob::$seen);
        $this->assertSame(0, $this->context()->depth());
        $this->assertSame($before, $this->configuration());
    }

    public function test_a_job_without_a_project_to_fail_in_is_dropped_and_nothing_of_it_is_handled_in_the_installation(): void
    {
        config(['projects.mode' => 'registry']);
        $before = $this->configuration();
        $failedIn = $this->recordWhereJobsFail();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            if (str_starts_with($event->message, 'projects: job discarded')) {
                $logged[] = $event->context;
            }
        });

        $jobs = [];

        foreach ([self::DELETED, self::FAILED, 'zzzzzzzzzzzzzzzzzzzz', 'not-a-ref', 42] as $ref) {
            $jobs[] = [$this->pushFor($ref), is_string($ref) ? $ref : '42'];
        }

        config(['projects.queue.require_ref' => true]);
        $jobs[] = [$this->push(new ProbeJob), null];

        foreach ($jobs as $index => [$job, $ref]) {
            config(['projects.queue.require_ref' => $ref === null]);

            $this->assertInstanceOf(ProjectUnavailableException::class, $this->work($job, tries: $index % 2 === 0 ? 5 : 1));
            $this->assertTrue($job->isDeleted(), 'removed from the queue');
            $this->assertTrue($job->hasFailed());
            $this->assertFalse($job->isReleased());
            $this->assertSame(0, $this->context()->depth());

            // Logged without its payload.
            $context = $logged[$index] ?? [];
            $this->assertSame([$job->uuid(), $ref, ProbeJob::class], [$context['uuid'] ?? null, $context['project_ref'] ?? null, $context['job'] ?? null]);
            $this->assertSame(['uuid', 'project_ref', 'job', 'reason'], array_keys($context));
            $this->assertSame(0, DB::table('job_statuses')->where('uuid', $job->uuid())->count(), 'no history row in the installation');
        }

        $this->assertCount(count($jobs), $logged);
        $this->assertSame([], ProbeJob::$failedIn, 'no failed() handler outside a project');
        $this->assertSame([], $failedIn->getArrayCopy(), 'no JobFailed listener (failed_jobs) outside a project');
        $this->assertSame([], ProbeJob::$seen);
        config(['projects.queue.require_ref' => false]);
        $this->assertSame($before, $this->configuration());
    }

    public function test_the_history_of_a_job_is_written_inside_its_project(): void
    {
        config(['projects.mode' => 'registry']);

        // The project is entered before any other listener of JobProcessing.
        $listeners = $this->app->make('events')->getRawListeners()[JobProcessing::class] ?? [];
        $first = $listeners[0] ?? null;
        $this->assertInstanceOf(Closure::class, $first);
        $this->assertInstanceOf(ProjectsServiceProvider::class, (new ReflectionFunction($first))->getClosureThis());

        $written = [];
        JobStatus::saving(function (JobStatus $row) use (&$written): void {
            $written[] = [$row->status, $this->context()->current()->ref, config('cache.prefix')];
        });

        $job = $this->pushIn(self::HISTORY, new ProbeJob);
        $this->assertNull($this->work($job));

        $this->assertSame([
            ['executing', self::HISTORY, 'project_h_'],
            ['finished', self::HISTORY, 'project_h_'],
        ], $written);
        $this->assertSame(self::HISTORY, ProbeJob::$seen[0]['ref']);
        $this->assertSame('finished', DB::table('job_statuses')->where('uuid', $job->uuid())->value('status'));
        $this->assertSame(0, $this->context()->depth());

        // Whatever the order of the listeners: the history enters the project by itself.
        $written = [];
        $again = $this->pushIn(self::HISTORY, new ProbeJob);
        $event = new JobProcessing('sync', $again);
        $this->app->make(RecordJobHistory::class)->onProcessing($event);
        $this->assertSame([['executing', self::HISTORY, 'project_h_']], $written);
        $this->assertSame(1, $this->context()->depth());

        // Idempotent: entered once, left once.
        $this->app->make(ProjectJobContext::class)->processing($event);
        $this->assertSame(1, $this->context()->depth());
        $this->app->make(ProjectJobContext::class)->attempted(new JobAttempted('sync', $again));
        $this->assertSame(0, $this->context()->depth());
    }

    public function test_a_job_without_a_ref_runs_in_the_installation_or_is_refused_when_required(): void
    {
        config(['projects.mode' => 'registry']);
        $base = $this->context()->base();

        $job = $this->push(new ProbeJob);
        $this->assertArrayNotHasKey('project_ref', $job->payload());
        $this->assertNull($this->work($job));
        $this->assertSame([$base->ref, 0, $base->dbName], [ProbeJob::$seen[0]['ref'], ProbeJob::$seen[0]['depth'], ProbeJob::$seen[0]['database']]);

        config(['projects.queue.require_ref' => true]);

        $refused = $this->push(new ProbeJob);
        $this->assertInstanceOf(ProjectUnavailableException::class, $this->work($refused, tries: 5));
        $this->assertTrue($refused->hasFailed());
        $this->assertTrue($refused->isDeleted());
        $this->assertSame([], ProbeJob::$failedIn);
        $this->assertCount(1, ProbeJob::$seen);

        // A job of the platform is marked and still runs, in the installation.
        $platform = $this->push(new PlatformProbeJob);
        $this->assertTrue($platform->payload()['platform_job']);
        $this->assertNull($this->work($platform));
        $this->assertSame($base->ref, ProbeJob::$seen[1]['ref']);

        // A job of a project is not affected.
        $this->assertNull($this->work($this->pushIn(self::A, new ProbeJob)));
        $this->assertSame(self::A, ProbeJob::$seen[2]['ref']);

        $this->assertArrayNotHasKey('platform', DB::getConnections(), 'the fake registry is the only one read');
    }
}
