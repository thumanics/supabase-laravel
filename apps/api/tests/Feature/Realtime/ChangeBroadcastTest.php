<?php

declare(strict_types=1);

namespace Tests\Feature\Realtime;

use App\Models\Category;
use App\Models\User;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use SupabaseLaravel\Realtime\Broadcasting\ChangeDispatcher;
use SupabaseLaravel\Realtime\Events\PostgresChange;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Realtime\Listener\NotificationListener;
use SupabaseLaravel\Realtime\Outbox\OutboxEntry;
use SupabaseLaravel\Realtime\RealtimeManager;

/**
 * The consumer: every pending change is broadcast once, to the subscribers
 * the RLS policies allow and to nobody else.
 */
class ChangeBroadcastTest extends RealtimeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createNotesTable();
        $this->publishNotes();
    }

    private function fakeChanges(): void
    {
        Event::fake([PostgresChange::class]);
    }

    public function test_an_insert_reaches_only_the_subscribers_allowed_to_see_the_row(): void
    {
        $this->fakeChanges();
        $owner = $this->makeUser();
        $stranger = $this->makeUser();
        $reader = $this->makeUser();
        $this->grantReadAll($reader);
        $unsubscribed = $this->makeUser();
        $this->grantReadAll($unsubscribed);

        foreach ([$owner, $stranger, $reader] as $user) {
            $this->subscribe($user, self::NOTES);
        }

        $id = $this->insertNote($owner, 'Owner only', 'hidden by the policy, not by a column');

        $this->assertSame(1, Realtime::drain());

        Event::assertDispatchedTimes(PostgresChange::class, 1);
        Event::assertDispatched(PostgresChange::class, function (PostgresChange $event) use ($owner, $reader, $id): bool {
            $this->assertSame([$this->userChannel($owner), $this->userChannel($reader)], $event->channelNames());
            $this->assertSame('postgres_changes', $event->broadcastAs());
            $this->assertSame('INSERT', $event->type());
            $this->assertSame(self::NOTES, $event->table());
            $this->assertSame('public', $event->payload['schema']);
            $this->assertSame(['id' => $id, 'user_id' => $owner->id, 'title' => 'Owner only', 'secret' => 'hidden by the policy, not by a column'], $event->payload['record']);
            $this->assertNull($event->payload['old_record']);
            $this->assertNotEmpty($event->payload['commit_timestamp']);

            return true;
        });
    }

    public function test_a_member_never_receives_another_users_row_while_an_administrator_does(): void
    {
        $this->fakeChanges();
        $member = $this->makeUser('user');
        $other = $this->makeUser('user');
        $admin = $this->makeUser('admin');

        foreach ([$member, $other, $admin] as $user) {
            $this->subscribe($user, 'users');
        }

        $this->setPublications(['users' => ['visibility' => 'row', 'hidden' => ['password', 'remember_token']]]);
        Realtime::publish('users');

        $newcomer = User::factory()->create();

        $this->assertSame(1, Realtime::drain());
        Event::assertDispatched(PostgresChange::class, function (PostgresChange $event) use ($admin, $newcomer): bool {
            $this->assertSame([$this->userChannel($admin)], $event->channelNames(), 'users_select_self_or_admin: only the administrator sees the new row');
            $this->assertSame($newcomer->id, $event->payload['record']['id']);
            $this->assertSame($newcomer->email, $event->payload['record']['email']);
            $this->assertArrayNotHasKey('password', $event->payload['record']);
            $this->assertArrayNotHasKey('remember_token', $event->payload['record']);

            return true;
        });

        $member->forceFill(['first_name' => 'Renamed'])->save();

        $this->assertSame(1, Realtime::drain());
        Event::assertDispatched(PostgresChange::class, function (PostgresChange $event) use ($member, $admin): bool {
            if ($event->type() !== 'UPDATE') {
                return false;
            }

            $this->assertSame([$this->userChannel($member), $this->userChannel($admin)], $event->channelNames(), 'a member sees their own row, the other member does not');
            $this->assertSame('Renamed', $event->payload['record']['first_name']);
            $this->assertSame(['id' => $member->id], $event->payload['old_record']);

            return true;
        });
    }

    public function test_a_delete_reaches_every_subscriber_with_the_key_only(): void
    {
        $this->fakeChanges();
        $owner = $this->makeUser();
        $stranger = $this->makeUser();
        $this->subscribe($owner, self::NOTES);
        $this->subscribe($stranger, self::NOTES);

        $id = $this->insertNote($owner, 'Doomed', 'never broadcast');
        Realtime::drain();
        DB::table(self::NOTES)->where('id', $id)->delete();

        $this->assertSame(1, Realtime::drain());
        Event::assertDispatched(PostgresChange::class, function (PostgresChange $event) use ($owner, $stranger, $id): bool {
            if ($event->type() !== 'DELETE') {
                return false;
            }

            $this->assertSame([$this->userChannel($owner), $this->userChannel($stranger)], $event->channelNames());
            $this->assertNull($event->payload['record']);
            $this->assertSame(['id' => $id], $event->payload['old_record'], 'the row is gone: nothing but its key, as Supabase does');

            return true;
        });
    }

    /**
     * REPLICA IDENTITY FULL makes the trigger capture the whole old row; in
     * row visibility that row was checked against nobody's policy, so the
     * payload never carries more than its key.
     */
    public function test_in_row_visibility_a_delete_carries_the_key_only_even_with_replica_identity_full(): void
    {
        $this->fakeChanges();
        DB::statement('alter table '.self::NOTES.' replica identity full');
        $owner = $this->makeUser();
        $stranger = $this->makeUser();
        $this->subscribe($owner, self::NOTES);
        $this->subscribe($stranger, self::NOTES);

        $id = $this->insertNote($owner, 'Private', 'the stranger must never read this');
        Realtime::drain();
        DB::table(self::NOTES)->where('id', $id)->delete();

        $this->assertSame('Private', json_decode((string) $this->outboxRows(self::NOTES)[1]->old_record, true)['title'], 'the outbox holds the full old row');
        $this->assertSame(1, Realtime::drain());
        Event::assertDispatched(PostgresChange::class, function (PostgresChange $event) use ($owner, $stranger, $id): bool {
            if ($event->type() !== 'DELETE') {
                return false;
            }

            $this->assertSame([$this->userChannel($owner), $this->userChannel($stranger)], $event->channelNames());
            $this->assertSame(['id' => $id], $event->payload['old_record'], 'the stranger gets the key, never the row');
            $this->assertNull($event->payload['record']);

            return true;
        });
    }

    public function test_an_ownership_transfer_hands_the_new_owner_the_key_only_as_old_record(): void
    {
        $this->fakeChanges();
        DB::statement('alter table '.self::NOTES.' replica identity full');
        $owner = $this->makeUser();
        $newOwner = $this->makeUser();
        $this->subscribe($owner, self::NOTES);
        $this->subscribe($newOwner, self::NOTES);

        $id = $this->insertNote($owner, 'Was mine', 'secret of the previous owner');
        Realtime::drain();
        DB::table(self::NOTES)->where('id', $id)->update(['user_id' => $newOwner->id, 'title' => 'Now yours', 'secret' => null]);

        $this->assertSame(1, Realtime::drain());
        Event::assertDispatched(PostgresChange::class, function (PostgresChange $event) use ($newOwner, $id): bool {
            if ($event->type() !== 'UPDATE') {
                return false;
            }

            $this->assertSame([$this->userChannel($newOwner)], $event->channelNames(), 'the previous owner no longer sees the row, the new one does');
            $this->assertSame('Now yours', $event->payload['record']['title']);
            $this->assertSame(['id' => $id], $event->payload['old_record'], 'the row the new owner could not read is not handed over');

            return true;
        });
    }

    public function test_in_table_visibility_the_old_record_follows_the_replica_identity_minus_the_hidden_columns(): void
    {
        $this->fakeChanges();
        $this->publishNotes(['visibility' => 'table', 'hidden' => ['secret']]);
        DB::statement('alter table '.self::NOTES.' replica identity full');
        $owner = $this->makeUser();

        $id = $this->insertNote($owner, 'Before', 'hidden');
        DB::table(self::NOTES)->where('id', $id)->update(['title' => 'After']);

        $this->assertSame(2, Realtime::drain());
        Event::assertDispatched(PostgresChange::class, function (PostgresChange $event) use ($owner, $id): bool {
            if ($event->type() !== 'UPDATE') {
                return false;
            }

            $this->assertSame(['private-realtime.'.self::NOTES], $event->channelNames());
            $this->assertSame(['id' => $id, 'user_id' => $owner->id, 'title' => 'Before'], $event->payload['old_record'], 'table visibility: the full old row, like Supabase');
            $this->assertSame(['id' => $id, 'user_id' => $owner->id, 'title' => 'After'], $event->payload['record']);

            return true;
        });
    }

    public function test_a_subscriber_blocked_after_joining_receives_nothing_any_more(): void
    {
        $this->fakeChanges();
        $owner = $this->makeUser();
        $this->subscribe($owner, self::NOTES);
        DB::table('users')->where('id', $owner->id)->update(['is_blocked' => true]);

        $this->insertNote($owner, 'For a blocked account');

        $this->assertSame(1, Realtime::drain());
        Event::assertNotDispatched(PostgresChange::class);
    }

    public function test_a_subscriber_no_longer_verified_receives_nothing_any_more(): void
    {
        $this->fakeChanges();
        $owner = $this->makeUser();
        $this->subscribe($owner, self::NOTES);
        DB::table('users')->where('id', $owner->id)->update(['email_verified_at' => null]);

        $this->insertNote($owner, 'For an unverified account');

        $this->assertSame(1, Realtime::drain());
        Event::assertNotDispatched(PostgresChange::class);
    }

    public function test_a_delete_never_reaches_a_blocked_subscriber(): void
    {
        $this->fakeChanges();
        $owner = $this->makeUser();
        $blocked = $this->makeUser();
        $this->subscribe($owner, self::NOTES);
        $this->subscribe($blocked, self::NOTES);

        $id = $this->insertNote($owner, 'Doomed');
        Realtime::drain();
        DB::table('users')->where('id', $blocked->id)->update(['is_blocked' => true]);
        DB::table(self::NOTES)->where('id', $id)->delete();

        $this->assertSame(1, Realtime::drain());
        Event::assertDispatched(PostgresChange::class, function (PostgresChange $event) use ($owner): bool {
            if ($event->type() !== 'DELETE') {
                return false;
            }

            $this->assertSame([$this->userChannel($owner)], $event->channelNames(), 'DELETE reaches every subscriber but a blocked one');

            return true;
        });
    }

    public function test_a_hidden_column_is_neither_stored_in_the_outbox_nor_broadcast(): void
    {
        $this->fakeChanges();
        $this->publishNotes(['visibility' => 'row', 'hidden' => ['secret']]);
        $owner = $this->makeUser();
        $this->subscribe($owner, self::NOTES);

        $id = $this->insertNote($owner, 'Visible', 'never leaves the table');

        $stored = json_decode((string) $this->outboxRows(self::NOTES)[0]->record, true);
        $this->assertSame('Visible', $stored['title']);
        $this->assertArrayNotHasKey('secret', $stored, 'the trigger strips the hidden column before the insert');

        $this->assertSame(1, Realtime::drain());
        Event::assertDispatched(PostgresChange::class, function (PostgresChange $event) use ($owner, $id): bool {
            $this->assertSame([$this->userChannel($owner)], $event->channelNames());
            $this->assertSame(['id' => $id, 'user_id' => $owner->id, 'title' => 'Visible'], $event->payload['record']);

            return true;
        });
    }

    /**
     * A poisoned entry: the table was published, written, then dropped. The
     * SQL error of the broadcast must not abort the claiming transaction
     * (25P02, the failure could not be recorded and the listener replayed
     * the same batch for ever).
     */
    public function test_a_change_whose_table_was_dropped_is_left_aside_and_the_next_batch_goes_through(): void
    {
        $this->fakeChanges();
        config(['realtime.outbox.max_attempts' => 1]);
        $this->setPublications([self::NOTES => ['visibility' => 'table'], 'categories' => ['visibility' => 'table']]);
        Realtime::publish('categories');
        $owner = $this->makeUser();
        $this->insertNote($owner, 'Orphaned by a drop');
        Schema::drop(self::NOTES);

        $this->assertSame(1, Realtime::drain(), 'the drain returns instead of dying');
        $row = $this->outboxRows(self::NOTES)[0];
        $this->assertNull($row->published_at);
        $this->assertSame(1, $row->attempts);
        $this->assertStringContainsString('does not exist', (string) $row->last_error);
        Event::assertNotDispatched(PostgresChange::class);

        Category::create(['name' => 'After the poison', 'order' => 1]);

        $this->assertSame(1, Realtime::drain(), 'the poisoned entry is left aside, the next batch is broadcast');
        Event::assertDispatchedTimes(PostgresChange::class, 1);
        Event::assertDispatched(PostgresChange::class, fn (PostgresChange $event): bool => $event->table() === 'categories');
    }

    public function test_a_table_visibility_change_is_broadcast_once_on_the_table_channel(): void
    {
        $this->fakeChanges();
        $this->setPublications(['categories' => ['visibility' => 'table']]);
        Realtime::publish('categories');

        $category = Category::create(['name' => 'Shared', 'order' => 1]);

        $this->assertSame(1, Realtime::drain());
        Event::assertDispatchedTimes(PostgresChange::class, 1);
        Event::assertDispatched(PostgresChange::class, function (PostgresChange $event) use ($category): bool {
            $this->assertSame(['private-realtime.categories'], $event->channelNames());
            $this->assertSame('INSERT', $event->type());
            $this->assertSame($category->id, $event->payload['record']['id']);
            $this->assertSame('Shared', $event->payload['record']['name']);

            return true;
        });
    }

    public function test_nobody_subscribed_means_nothing_is_broadcast(): void
    {
        $this->fakeChanges();
        $owner = $this->makeUser();
        $this->insertNote($owner, 'Unheard');

        $this->assertSame(1, Realtime::drain());

        Event::assertNotDispatched(PostgresChange::class);
        $this->assertNotNull($this->outboxRows(self::NOTES)[0]->published_at, 'the change is consumed all the same');
    }

    public function test_a_change_is_broadcast_once_whatever_the_number_of_drains(): void
    {
        $this->fakeChanges();
        $owner = $this->makeUser();
        $this->subscribe($owner, self::NOTES);
        $this->insertNote($owner, 'Once');

        $this->assertSame(1, Realtime::drain());
        $this->assertSame(0, Realtime::drain());
        $this->assertSame(0, $this->artisan('realtime:listen', ['--drain' => true])->run());

        Event::assertDispatchedTimes(PostgresChange::class, 1);
        $this->assertNotNull($this->outboxRows(self::NOTES)[0]->published_at);
    }

    public function test_a_failed_broadcast_is_retried_then_left_aside_with_its_error(): void
    {
        $this->fakeChanges();
        config(['realtime.outbox.max_attempts' => 2]);
        $owner = $this->makeUser();
        $this->subscribe($owner, self::NOTES);
        $this->insertNote($owner, 'Unlucky');

        $this->app->instance(ChangeDispatcher::class, new class extends ChangeDispatcher
        {
            public function __construct() {}

            public function flush(): void {}

            public function dispatch(OutboxEntry $entry): array
            {
                throw new RuntimeException('Soketi unreachable');
            }
        });
        $this->app->forgetInstance(NotificationListener::class);
        $this->app->forgetInstance(RealtimeManager::class);
        Realtime::clearResolvedInstance(RealtimeManager::class);

        $this->assertSame(1, Realtime::drain());
        $row = $this->outboxRows(self::NOTES)[0];
        $this->assertNull($row->published_at);
        $this->assertSame(1, $row->attempts);
        $this->assertStringContainsString('Soketi unreachable', (string) $row->last_error);

        $this->assertSame(1, Realtime::drain(), 'retried once more');
        $this->assertSame(0, Realtime::drain(), 'max_attempts reached: left aside, not retried forever');
        $this->assertSame(2, $this->outboxRows(self::NOTES)[0]->attempts);
        Event::assertNotDispatched(PostgresChange::class);
    }

    public function test_a_change_of_a_table_no_longer_published_is_dropped(): void
    {
        $this->fakeChanges();
        $owner = $this->makeUser();
        $this->subscribe($owner, self::NOTES);
        $this->insertNote($owner, 'Orphan');
        $this->setPublications([]);

        $this->assertSame(1, Realtime::drain());

        Event::assertNotDispatched(PostgresChange::class);
        $this->assertNotNull($this->outboxRows(self::NOTES)[0]->published_at);
    }

    public function test_the_payload_reaches_the_broadcaster_under_the_configured_event_name(): void
    {
        $spy = $this->spyBroadcaster();
        $owner = $this->makeUser();
        $this->subscribe($owner, self::NOTES);
        $id = $this->insertNote($owner, 'For real');

        $this->assertSame(1, Realtime::drain());

        $this->assertCount(1, $spy->sent);
        $this->assertSame('postgres_changes', $spy->sent[0]['event']);
        $this->assertSame([$this->userChannel($owner)], array_map('strval', $spy->sent[0]['channels']));
        $this->assertSame('INSERT', $spy->sent[0]['payload']['type']);
        $this->assertSame($id, $spy->sent[0]['payload']['record']['id']);
    }

    /**
     * Replaces the broadcaster with one that records what would be sent.
     */
    private function spyBroadcaster(): object
    {
        $spy = new class extends Broadcaster
        {
            /** @var list<array{channels: array<int, mixed>, event: string, payload: array<string, mixed>}> */
            public array $sent = [];

            public function auth($request): mixed
            {
                return null;
            }

            public function validAuthenticationResponse($request, $result): mixed
            {
                return null;
            }

            public function broadcast(array $channels, $event, array $payload = []): void
            {
                $this->sent[] = ['channels' => $channels, 'event' => $event, 'payload' => $payload];
            }
        };

        $manager = app(BroadcastManager::class);
        $manager->extend('spy', fn () => $spy);
        config([
            'broadcasting.connections.spy' => ['driver' => 'spy'],
            'broadcasting.default' => 'spy',
        ]);
        $manager->forgetDrivers();

        return $spy;
    }
}
