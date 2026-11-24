<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Models\Platform\PlatformProject;
use App\Projects\ConsoleProject;
use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use App\Projects\Scheduling\ProjectEventMutex;
use App\Projects\Scheduling\ProjectSchedulingMutex;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\Feature\Projects\Support\ProbeJob;

/**
 * The scheduler per project. The projects share the database of the tests
 * (see ProjectsTestCase), so entering one never purges the connection.
 */
class ProjectScheduleTest extends ProjectsTestCase
{
    private const A = 'aaaaaaaaaaaaaaaaaaaa';

    private const B = 'bbbbbbbbbbbbbbbbbbbb';

    private const SUSPENDED = 'ssssssssssssssssssss';

    protected function setUp(): void
    {
        parent::setUp();

        ProbeJob::$seen = [];
        $this->installPlatform();
        $this->registerProject('a', 'a.projects.test', cors: ['https://app-a.test']);
        $this->registerProject('b', 'b.projects.test', cors: ['https://app-b.test']);
        $this->registerProject('s', 's.projects.test', status: 'suspended');
        $this->registerProject('d', 'd.projects.test', status: 'deleting');
        $this->registerProject('p', 'p.projects.test', status: 'provisioning');
    }

    protected function tearDown(): void
    {
        while ($this->context()->depth() > 0) {
            $this->context()->leave();
        }

        parent::tearDown();
    }

    private function context(): ProjectContext
    {
        return $this->app->make(ProjectContext::class);
    }

    private function project(string $ref): Project
    {
        return $this->app->make(ProjectRegistry::class)->findByRef($ref) ?? throw new RuntimeException('no project');
    }

    public function test_the_tick_starts_one_scheduler_per_active_project_and_skips_the_others(): void
    {
        config(['projects.mode' => 'registry', 'projects.schedule.concurrency' => 2]);
        $this->travelTo(now()->setTime(10, 17));
        $started = [];
        Process::fake(function (PendingProcess $process) use (&$started) {
            $this->assertSame('schedule:run', last((array) $process->command));
            $this->assertSame(base_path(), $process->path);
            $started[] = $process->environment[ConsoleProject::VARIABLE] ?? null;

            return Process::result();
        });

        $this->assertSame(0, Artisan::call('projects:schedule-run'), Artisan::output());

        $installation = PlatformProject::query()->orderBy('id')->firstOrFail()->ref;

        sort($started);
        $expected = [$installation, self::A, self::B];
        sort($expected);
        $this->assertSame($expected, $started, 'one process per active project, none for a suspended, deleted or unfinished one');
        $this->assertSame(0, $this->context()->depth());
    }

    public function test_a_scheduler_that_fails_for_a_project_is_reported_and_the_others_still_run(): void
    {
        config(['projects.mode' => 'registry']);
        $this->travelTo(now()->setTime(10, 17));
        $ran = [];
        Process::fake(function (PendingProcess $process) use (&$ran) {
            $ref = $process->environment[ConsoleProject::VARIABLE] ?? '';
            $ran[] = $ref;

            return Process::result(exitCode: $ref === self::A ? 1 : 0);
        });

        $this->assertSame(1, Artisan::call('projects:schedule-run'));
        $this->assertStringContainsString(self::A, Artisan::output());
        $this->assertContains(self::B, $ran);
    }

    public function test_a_slow_project_holds_one_slot_and_the_next_ones_start_as_soon_as_another_is_done(): void
    {
        config(['projects.mode' => 'registry', 'projects.schedule.concurrency' => 2]);
        $this->travelTo(now()->setTime(10, 17));
        Sleep::fake(syncWithCarbon: true);
        $this->registerProject('c', 'c.projects.test');
        $installation = PlatformProject::query()->orderBy('id')->firstOrFail()->ref;
        $polls = 0;
        $startedAt = [];

        Process::fake(function (PendingProcess $process) use ($installation, &$startedAt, &$polls) {
            $ref = (string) ($process->environment[ConsoleProject::VARIABLE] ?? '');
            $startedAt[$ref] = $polls;

            // The first project is slow: 20 polls. The others are done at once.
            return Process::describe()->iterations($ref === $installation ? 20 : 0);
        });
        Sleep::whenFakingSleep(function () use (&$polls): void {
            $polls++;
        });

        $exit = Artisan::call('projects:schedule-run');
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);

        // All four ran, and the three fast ones did not wait for the slow one:
        // with batches of two, C would only have started after the 20 polls.
        $this->assertSame([$installation, self::A, self::B, str_repeat('c', 20)], array_keys($startedAt));
        $this->assertLessThanOrEqual(2, $startedAt[str_repeat('c', 20)]);
        $this->assertGreaterThanOrEqual(19, $polls);

        $done = [];
        preg_match_all('/Project (\w{20}): schedule run\./', $output, $done);
        $this->assertSame([self::A, self::B, str_repeat('c', 20), $installation], $done[1], 'the slow one ends last, the others were not held back');
    }

    public function test_a_scheduler_that_does_not_end_is_stopped_after_its_delay_and_reported(): void
    {
        config(['projects.mode' => 'registry', 'projects.schedule.concurrency' => 1]);
        $this->travelTo($start = now()->setTime(10, 17));
        Sleep::fake(syncWithCarbon: true);
        $this->assertSame(55, config('projects.schedule.timeout'));
        $ran = [];
        Process::fake(function (PendingProcess $process) use (&$ran) {
            $ref = (string) ($process->environment[ConsoleProject::VARIABLE] ?? '');
            $ran[] = $ref;

            return Process::describe()->iterations($ref === self::A ? PHP_INT_MAX : 0)->exitCode($ref === self::A ? 143 : 0);
        });

        $this->assertSame(1, Artisan::call('projects:schedule-run'));
        $output = Artisan::output();

        $this->assertStringContainsString('Project '.self::A.': schedule:run stopped after 55 seconds.', $output);
        $this->assertStringContainsString('Project '.self::B.': schedule run.', $output);
        $this->assertContains(self::B, $ran, 'the projects behind it still run');
        $elapsed = $start->diffInSeconds(now());
        $this->assertGreaterThanOrEqual(55, $elapsed);
        $this->assertLessThan(57, $elapsed, 'the tick ends within its minute');
    }

    public function test_single_mode_is_plain_schedule_run(): void
    {
        $this->assertSame('single', config('projects.mode'));
        Process::fake();

        $called = 0;
        $this->app->make(Kernel::class)->registerCommand(new class($called) extends Command
        {
            protected $signature = 'schedule:run';

            public function __construct(private int &$called)
            {
                parent::__construct();
            }

            public function handle(): int
            {
                $this->called++;

                return 7;
            }
        });

        $this->assertSame(7, Artisan::call('projects:schedule-run'));
        $this->assertSame(1, $called);
        Process::assertNothingRan();
    }

    public function test_a_console_process_started_for_a_project_runs_inside_it_or_not_at_all(): void
    {
        $console = $this->app->make(ConsoleProject::class);

        // Single mode: the variable is ignored.
        $console->enter(self::A);
        $this->assertSame(0, $this->context()->depth());

        config(['projects.mode' => 'registry']);

        foreach ([self::SUSPENDED, 'dddddddddddddddddddd', 'pppppppppppppppppppp', 'zzzzzzzzzzzzzzzzzzzz', 'not-a-ref'] as $ref) {
            try {
                $console->enter($ref);
                $this->fail("Entered {$ref}.");
            } catch (RuntimeException $e) {
                $this->assertSame(0, $this->context()->depth());
            }
        }

        $console->enter(self::A);
        $this->assertSame(1, $this->context()->depth());
        $this->assertSame(self::A, $this->context()->current()->ref);
        $this->assertSame(['https://app-a.test'], config('cors.allowed_origins'));
    }

    public function test_a_task_scheduled_in_a_runs_in_a_and_is_never_started_for_b(): void
    {
        config(['projects.mode' => 'registry']);

        // What the scheduler process of A does: its schedule is built and run inside A.
        $this->context()->run($this->project(self::A), function (): void {
            $schedule = new Schedule;
            $schedule->job(new ProbeJob)->everyMinute();

            foreach ($schedule->dueEvents($this->app) as $event) {
                $event->run($this->app);
            }
        });

        $this->assertSame([self::A], array_column(ProbeJob::$seen, 'ref'));
        $this->assertSame([['https://app-a.test']], array_column(ProbeJob::$seen, 'cors'));
        $this->assertSame(0, $this->context()->depth());
    }

    public function test_scheduler_locks_are_per_project(): void
    {
        config(['projects.mode' => 'registry']);

        $schedule = new Schedule;
        $this->assertInstanceOf(ProjectEventMutex::class, (fn () => $this->eventMutex)->call($schedule));
        $this->assertInstanceOf(ProjectSchedulingMutex::class, (fn () => $this->schedulingMutex)->call($schedule));

        $event = $schedule->command('inspire')->everyMinute()->withoutOverlapping()->onOneServer();
        $events = $this->app->make(ProjectEventMutex::class);
        $servers = $this->app->make(ProjectSchedulingMutex::class);
        $now = now();
        $name = $event->mutexName();

        $a = $this->project(self::A);
        $b = $this->project(self::B);

        $this->context()->run($a, function () use ($events, $servers, $event, $now): void {
            $this->assertTrue($events->create($event));
            $this->assertFalse($events->create($event), 'A is locked for A');
            $this->assertTrue($events->exists($event));
            $this->assertTrue($servers->create($event, $now));
            $this->assertFalse($servers->create($event, $now));
        });

        $this->context()->run($b, function () use ($events, $servers, $event, $now): void {
            $this->assertFalse($events->exists($event), 'the lock of A is not the lock of B');
            $this->assertTrue($events->create($event));
            $this->assertTrue($servers->create($event, $now));
            $events->forget($event);
            $this->assertFalse($events->exists($event));
        });

        $this->context()->run($a, fn () => $this->assertTrue($events->exists($event), 'B released its own lock only'));

        // Outside a project the name is the framework's, untouched.
        $this->assertFalse($events->exists($event));
        $this->assertSame($name, $event->mutexName());
        $this->assertTrue($events->create($event));

        config(['projects.mode' => 'single']);
        $this->assertTrue($events->exists($event));
        $this->context()->run($a, fn () => $this->assertTrue($events->exists($event), 'single mode: one name, as before'));
    }
}
