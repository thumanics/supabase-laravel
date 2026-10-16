<?php

declare(strict_types=1);

namespace Tests\Feature\Realtime;

use Illuminate\Support\Facades\Event;
use PDO;
use SupabaseLaravel\Realtime\Events\PostgresChange;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Realtime\Listener\NotificationListener;

/**
 * End to end, with real commits: a second PDO connection writes a published
 * table (committed, so pg_notify fires), the listener wakes up on the
 * NOTIFY and broadcasts to the users the RLS policies allow. The table is
 * created and dropped outside the test transaction for the same reason.
 */
class ListenCommandTest extends RealtimeTestCase
{
    private const TABLE = 'realtime_e2e_notes';

    private PDO $writer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->writer = $this->openWriter();
        $this->writer->exec('drop table if exists '.self::TABLE.' cascade');
        $this->writer->exec(<<<'SQL'
            create table realtime_e2e_notes (id bigserial primary key, user_id bigint not null, title text not null);
            alter table realtime_e2e_notes enable row level security;
            grant select, insert, update, delete on realtime_e2e_notes to anon, authenticated;
            create policy realtime_e2e_notes_owner on realtime_e2e_notes for all to authenticated
                using ((select auth.uid()) = user_id) with check ((select auth.uid()) = user_id);
            create trigger realtime_outbox after insert or update or delete on realtime_e2e_notes
                for each row execute function realtime.capture_changes();
            SQL);

        $this->setPublications([self::TABLE => ['visibility' => 'row']]);
        Event::fake([PostgresChange::class]);

        // After the test transaction rolled back (locks released): drop the
        // committed fixture and the outbox rows it produced.
        $this->beforeApplicationDestroyed(function (): void {
            $this->writer->exec('delete from realtime_outbox where table_name = '.$this->writer->quote(self::TABLE));
            $this->writer->exec('drop table if exists '.self::TABLE.' cascade');
        });
    }

    /**
     * Programme criterion: a row inserted in the database shows up live, at
     * the users allowed to see it and nobody else.
     */
    public function test_an_insert_committed_while_listening_is_broadcast_live_to_the_allowed_user_only(): void
    {
        $owner = $this->makeUser();
        $stranger = $this->makeUser();
        $this->subscribe($owner, self::TABLE);
        $this->subscribe($stranger, self::TABLE);

        $iterations = 0;
        Realtime::listen(interval: 600, tick: function (NotificationListener $listener, int $iteration) use (&$iterations, $owner): bool {
            $iterations = $iteration;

            if ($iteration === 1) {
                // Committed while the listener waits: pg_notify fires at commit.
                $this->writer->exec("insert into realtime_e2e_notes (user_id, title) values ({$owner->id}, 'Live')");

                return true;
            }

            return $listener->notifications === 0 && $iteration < 10;
        });

        $this->assertGreaterThanOrEqual(1, app(NotificationListener::class)->notifications, 'the listener was woken up by NOTIFY, not by the timer (interval = 600s)');
        $this->assertLessThanOrEqual(3, $iterations);

        Event::assertDispatchedTimes(PostgresChange::class, 1);
        Event::assertDispatched(PostgresChange::class, function (PostgresChange $event) use ($owner): bool {
            $this->assertSame([$this->userChannel($owner)], $event->channelNames(), 'the stranger, subscribed too, receives nothing');
            $this->assertSame('INSERT', $event->type());
            $this->assertSame('Live', $event->payload['record']['title']);

            return true;
        });
    }

    public function test_changes_captured_while_the_listener_was_down_are_broadcast_by_the_next_drain(): void
    {
        $owner = $this->makeUser();
        $this->subscribe($owner, self::TABLE);

        $this->writer->exec("insert into realtime_e2e_notes (user_id, title) values ({$owner->id}, 'While down 1'), ({$owner->id}, 'While down 2')");

        $this->artisan('realtime:listen', ['--drain' => true])
            ->expectsOutputToContain('2 change(s) broadcast.')
            ->assertSuccessful();
        Event::assertDispatchedTimes(PostgresChange::class, 2);

        $this->artisan('realtime:listen', ['--drain' => true])
            ->expectsOutputToContain('0 change(s) broadcast.')
            ->assertSuccessful();
        Event::assertDispatchedTimes(PostgresChange::class, 2);
    }

    public function test_the_listener_also_drains_at_start_up_and_stops_on_its_timeout(): void
    {
        $owner = $this->makeUser();
        $this->subscribe($owner, self::TABLE);
        $this->writer->exec("insert into realtime_e2e_notes (user_id, title) values ({$owner->id}, 'Before start')");

        $started = microtime(true);
        $this->artisan('realtime:listen', ['--timeout' => 1, '--interval' => 600])
            ->expectsOutputToContain('1 change(s) broadcast')
            ->assertSuccessful();

        $this->assertLessThan(5, microtime(true) - $started);
        Event::assertDispatchedTimes(PostgresChange::class, 1);
    }

    private function openWriter(): PDO
    {
        $config = (array) config('database.connections.'.config('database.default'));

        return new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
            (string) $config['username'],
            (string) $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }
}
