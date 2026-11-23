<?php

declare(strict_types=1);

namespace Tests\Feature\Realtime;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use SupabaseLaravel\Realtime\Events\DatabaseBroadcast;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Realtime\Schema\BroadcastSchema;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * Broadcast from the Database (realtime.send / realtime.broadcast_changes
 * called by a trigger, relayed by the listener) and Broadcast Replay
 * (GET /realtime/v1/replay: the missed messages of ONE private channel,
 * for who may join it).
 */
class DatabaseBroadcastTest extends RealtimeTestCase
{
    private const ORDERS = 'realtime_orders';

    protected function setUp(): void
    {
        parent::setUp();

        // The rule of the channel `private-orders.{user id}`: its owner only.
        Broadcast::channel('orders.{id}', static fn (User $user, string $id): bool => (string) $user->id === $id);
        Broadcast::channel('refused.{id}', static fn (): bool => false);
    }

    private function createOrders(bool $definer = true): void
    {
        Schema::create(self::ORDERS, function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->text('status');

            $table->enableRowLevelSecurity();
            $table->grantTo(['authenticated']);
            $table->policy('realtime_orders_owner')->for('all')->to('authenticated')->usingAndCheck('(select auth.uid()) = user_id');
        });

        $security = $definer ? 'security definer' : 'security invoker';

        DB::unprepared(<<<SQL
            create function public.realtime_orders_notify() returns trigger
            language plpgsql {$security} set search_path = ''
            as \$\$
            begin
                perform realtime.send(
                    pg_catalog.jsonb_build_object('id', NEW.id, 'status', NEW.status),
                    'order.saved',
                    'orders.' || NEW.user_id,
                    true
                );
                return null;
            end
            \$\$;

            create trigger realtime_orders_notify after insert or update on public.realtime_orders
            for each row execute function public.realtime_orders_notify();
            SQL);
    }

    private function send(string $topic, string $event = 'ping', array $payload = ['n' => 1], bool $private = true): int
    {
        DB::statement('select realtime.send(?::jsonb, ?, ?, ?)', [json_encode($payload), $event, $topic, $private]);

        return (int) DB::table('realtime_broadcasts')->max('id');
    }

    /**
     * Marks a message as relayed at a given instant (what the drain does).
     */
    private function relayedAt(int $id, Carbon $at, ?Carbon $createdAt = null): void
    {
        DB::table('realtime_broadcasts')->where('id', $id)->update([
            'published_at' => $at->toIso8601String(),
            'created_at' => ($createdAt ?? $at)->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function replay(array $query): TestResponse
    {
        return $this->getJson('/realtime/v1/replay?'.http_build_query($query));
    }

    public function test_only_the_trusted_roles_may_call_the_functions_and_nobody_reads_the_table(): void
    {
        $privilege = static fn (string $role, string $function): bool => (bool) DB::selectOne('select has_function_privilege(?, ?, ?) as ok', [$role, $function, 'execute'])->ok;

        foreach (['realtime.send(jsonb, text, text, boolean)', 'realtime.broadcast_changes(text, text, text, text, text, record, record, text)'] as $function) {
            $this->assertFalse($privilege('anon', $function));
            $this->assertFalse($privilege('authenticated', $function));
            $this->assertTrue($privilege('service_role', $function));
        }

        foreach (['anon', 'authenticated'] as $role) {
            foreach (['select', 'insert', 'update', 'delete'] as $action) {
                $this->assertFalse((bool) DB::selectOne('select has_table_privilege(?, ?, ?) as ok', [$role, 'public.realtime_broadcasts', $action])->ok);
            }
        }

        $definition = (string) DB::selectOne("select pg_get_functiondef('realtime.send(jsonb, text, text, boolean)'::regprocedure) as def")->def;
        $this->assertStringContainsString('SECURITY DEFINER', $definition);
        $this->assertStringContainsString("search_path TO ''", $definition);

        $this->expectException(InvalidArgumentException::class);
        Realtime::publish('realtime_broadcasts');
    }

    public function test_a_trigger_sends_a_message_that_the_listener_relays_once_to_the_channel_of_its_topic(): void
    {
        Event::fake([DatabaseBroadcast::class]);
        $this->createOrders();
        $owner = $this->makeUser();

        // The write runs under `authenticated`, as through /rest/v1: the
        // SECURITY DEFINER trigger function may call realtime.send().
        $id = Rls::asUser($owner, fn (): int => (int) DB::table(self::ORDERS)->insertGetId(['user_id' => $owner->id, 'status' => 'paid']));

        $this->assertSame(1, Realtime::drain());

        Event::assertDispatchedTimes(DatabaseBroadcast::class, 1);
        Event::assertDispatched(DatabaseBroadcast::class, function (DatabaseBroadcast $event) use ($owner, $id): bool {
            $this->assertSame("private-orders.{$owner->id}", $event->broadcastOn()->name);
            $this->assertSame('order.saved', $event->broadcastAs());
            $this->assertSame(['id' => $id, 'status' => 'paid', '__id' => $event->message->id], $event->broadcastWith());

            return true;
        });

        // Relayed once, and kept for the replay.
        $this->assertSame(0, Realtime::drain());
        Event::assertDispatchedTimes(DatabaseBroadcast::class, 1);
        $this->assertDatabaseCount('realtime_broadcasts', 1);
        $this->assertNotNull(DB::table('realtime_broadcasts')->value('published_at'));
    }

    public function test_a_plain_trigger_fired_under_a_user_role_may_not_send(): void
    {
        $this->createOrders(definer: false);
        $owner = $this->makeUser();

        try {
            Rls::asUser($owner, fn () => DB::table(self::ORDERS)->insert(['user_id' => $owner->id, 'status' => 'paid']));
            $this->fail('An invoker trigger sent a message under the role authenticated.');
        } catch (QueryException $exception) {
            $this->assertSame('42501', (string) $exception->getCode());
        }

        $this->assertDatabaseCount('realtime_broadcasts', 0);
    }

    public function test_a_rolled_back_write_sends_nothing_and_invalid_arguments_are_refused(): void
    {
        $this->createOrders();
        $owner = $this->makeUser();

        DB::beginTransaction();
        DB::table(self::ORDERS)->insert(['user_id' => $owner->id, 'status' => 'draft']);
        DB::rollBack();
        $this->assertDatabaseCount('realtime_broadcasts', 0);

        foreach ([
            ['bad topic!', 'ping', '{}'],
            ['orders.1', 'pusher:error', '{}'],
            ['orders.1', 'pusher_internal:member_added', '{}'],
            ['orders.1', 'client-typing', '{}'],
            ['orders.1', 'ping', '[1, 2]'],
            ['orders.1', 'ping', '"text"'],
        ] as [$topic, $event, $payload]) {
            DB::beginTransaction();

            try {
                DB::statement('select realtime.send(?::jsonb, ?, ?, true)', [$payload, $event, $topic]);
                $this->fail("realtime.send accepted [{$topic}, {$event}, {$payload}].");
            } catch (QueryException $exception) {
                $this->assertSame('22023', (string) $exception->getCode());
            } finally {
                DB::rollBack();
            }
        }
    }

    public function test_broadcast_changes_sends_the_row_and_a_public_topic_keeps_its_name(): void
    {
        Event::fake([DatabaseBroadcast::class]);
        Schema::create('realtime_scores', function (Blueprint $table): void {
            $table->id();
            $table->text('label');
        });
        DB::unprepared(<<<'SQL'
            create function public.realtime_scores_changes() returns trigger language plpgsql security definer set search_path = '' as $$
            begin
                perform realtime.broadcast_changes('scores', TG_OP, TG_OP, TG_TABLE_NAME, TG_TABLE_SCHEMA, NEW, OLD);
                return null;
            end
            $$;
            create trigger realtime_scores_changes after insert on public.realtime_scores
            for each row execute function public.realtime_scores_changes();
            SQL);

        $id = (int) DB::table('realtime_scores')->insertGetId(['label' => 'first']);
        $this->send('scoreboard', 'tick', ['n' => 2], false);

        $this->assertSame(2, Realtime::drain());

        $events = Event::dispatched(DatabaseBroadcast::class)->map(static fn (array $arguments): DatabaseBroadcast => $arguments[0])->values();
        $this->assertSame('private-scores', $events[0]->broadcastOn()->name);
        $this->assertSame('INSERT', $events[0]->broadcastAs());
        $this->assertSame(['id' => $id, 'label' => 'first'], $events[0]->message->payload['record']);
        $this->assertSame('realtime_scores', $events[0]->message->payload['table']);
        $this->assertNull($events[0]->message->payload['old_record']);

        $this->assertSame('scoreboard', $events[1]->broadcastOn()->name);
        $this->assertFalse($events[1]->message->private);
    }

    public function test_a_replay_gives_the_missed_messages_of_the_channel_inside_the_window_only(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $topic = "orders.{$owner->id}";
        $now = Carbon::now();

        $old = $this->send($topic, 'order.saved', ['n' => 1]);
        $this->relayedAt($old, $now->copy()->subHours(2));
        $missed = $this->send($topic, 'order.saved', ['n' => 2]);
        $this->relayedAt($missed, $now->copy()->subMinutes(10));
        $latest = $this->send($topic, 'order.shipped', ['n' => 3]);
        $this->relayedAt($latest, $now->copy()->subMinutes(5));
        // Not relayed yet: it will arrive live.
        $this->send($topic, 'order.saved', ['n' => 4]);
        // Another topic, and a public message that carries the same name.
        $foreign = $this->send("orders.{$other->id}", 'order.saved', ['n' => 5]);
        $this->relayedAt($foreign, $now->copy()->subMinutes(5));
        DB::table('realtime_broadcasts')->insert(['topic' => "private-{$topic}", 'event' => 'forged', 'payload' => '{}', 'private' => false, 'created_at' => $now, 'published_at' => $now]);

        Sanctum::actingAs($owner);

        $response = $this->replay(['topic' => $topic, 'since' => $now->copy()->subHour()->toIso8601String()])->assertOk();
        $response->assertJsonPath('data.topic', "private-{$topic}");
        $this->assertSame([$missed, $latest], array_column($response->json('data.messages'), 'id'));
        $response->assertJsonPath('data.messages.0.event', 'order.saved');
        $response->assertJsonPath('data.messages.0.payload', ['n' => 2]);
        $response->assertJsonPath('data.messages.1.event', 'order.shipped');
        $this->assertNotEmpty($response->json('data.server_time'));

        // Epoch milliseconds, the full channel name, and the limit: the most recent ones.
        $response = $this->replay(['topic' => "private-{$topic}", 'since' => (string) $now->copy()->subHours(3)->getTimestampMs(), 'limit' => 2])->assertOk();
        $this->assertSame([$missed, $latest], array_column($response->json('data.messages'), 'id'));

        config(['realtime.broadcast.replay.max_limit' => 1]);
        $response = $this->replay(['topic' => $topic, 'since' => $now->copy()->subHours(3)->toIso8601String(), 'limit' => 500])->assertOk();
        $this->assertSame([$latest], array_column($response->json('data.messages'), 'id'));
    }

    public function test_a_replay_never_goes_back_further_than_the_retention(): void
    {
        $owner = $this->makeUser();
        $topic = "orders.{$owner->id}";
        $expired = $this->send($topic);
        $this->relayedAt($expired, Carbon::now()->subDays(5));
        $kept = $this->send($topic);
        $this->relayedAt($kept, Carbon::now()->subDays(2));

        Sanctum::actingAs($owner);

        $response = $this->replay(['topic' => $topic, 'since' => Carbon::now()->subDays(30)->toIso8601String()])->assertOk();
        $this->assertSame([$kept], array_column($response->json('data.messages'), 'id'));

        $this->artisan('realtime:prune-broadcasts')->assertSuccessful();
        $this->assertSame([$kept], DB::table('realtime_broadcasts')->pluck('id')->all());
    }

    public function test_a_private_channel_is_not_replayed_without_the_right_to_join_it(): void
    {
        $owner = $this->makeUser();
        $stranger = $this->makeUser();
        $now = Carbon::now();
        $since = $now->copy()->subHour()->toIso8601String();

        foreach (["orders.{$owner->id}", 'refused.1', 'undeclared.1'] as $topic) {
            $this->relayedAt($this->send($topic), $now->copy()->subMinutes(5));
        }

        $this->replay(['topic' => "orders.{$owner->id}", 'since' => $since])->assertUnauthorized();

        Sanctum::actingAs($stranger);
        // The rule says no, the rule returns false for everybody, no rule at all.
        $this->replay(['topic' => "orders.{$owner->id}", 'since' => $since])->assertForbidden()->assertJsonPath('data', null);
        $this->replay(['topic' => "private-orders.{$owner->id}", 'since' => $since])->assertForbidden();
        $this->replay(['topic' => 'refused.1', 'since' => $since])->assertForbidden();
        $this->replay(['topic' => 'undeclared.1', 'since' => $since])->assertForbidden();
        $this->replay(['topic' => 'orders.*', 'since' => $since])->assertStatus(422);
        $this->replay(['topic' => "orders.{$owner->id}"])->assertStatus(422);

        // An unverified account is refused its own channel.
        $unverified = $this->makeUser(verified: false);
        $this->relayedAt($this->send("orders.{$unverified->id}"), $now->copy()->subMinutes(5));
        Sanctum::actingAs($unverified);
        $this->assertContains($this->replay(['topic' => "orders.{$unverified->id}", 'since' => $since])->status(), [401, 403]);
    }

    public function test_installing_again_never_keeps_a_grant_made_on_a_previous_function(): void
    {
        $privilege = static fn (string $role, string $function): bool => (bool) DB::selectOne('select has_function_privilege(?, ?, ?) as ok', [$role, $function, 'execute'])->ok;
        $functions = ['realtime.send(jsonb, text, text, boolean)', 'realtime.broadcast_changes(text, text, text, text, text, record, record, text)'];

        // What a previous owner of the name (or a mistake) may have left.
        foreach ($functions as $function) {
            DB::unprepared("grant execute on function {$function} to anon, authenticated, public");
            $this->assertTrue($privilege('anon', $function));
        }

        $this->assertTrue(app(BroadcastSchema::class)->install());

        foreach ($functions as $function) {
            $this->assertFalse($privilege('anon', $function));
            $this->assertFalse($privilege('authenticated', $function));
            $this->assertTrue($privilege('service_role', $function));
        }

        // A role the configuration lists gets it; anon never does.
        config(['realtime.broadcast.execute_roles' => ['service_role', 'authenticated', 'anon', 'public']]);
        $this->assertTrue(app(BroadcastSchema::class)->install());

        foreach ($functions as $function) {
            $this->assertTrue($privilege('authenticated', $function));
            $this->assertFalse($privilege('anon', $function));
        }
    }

    public function test_a_role_that_does_not_own_the_functions_leaves_them_and_the_transaction_intact(): void
    {
        DB::statement('set local role authenticated');

        try {
            $this->assertFalse(app(BroadcastSchema::class)->install());
            // The surrounding transaction is still usable.
            $this->assertSame(1, (int) DB::selectOne('select 1 as ok')->ok);
        } finally {
            DB::statement('reset role');
        }

        $this->assertSame(BroadcastSchema::MARKER, DB::selectOne("select obj_description(to_regprocedure('realtime.send(jsonb, text, text, boolean)'), 'pg_proc') as marker")->marker);
        $this->assertGreaterThan(0, $this->send('orders.1'));
    }

    public function test_the_functions_carry_the_package_marker_and_are_installed_again_by_sync(): void
    {
        $marker = static fn (): ?string => DB::selectOne("select obj_description(to_regprocedure('realtime.send(jsonb, text, text, boolean)'), 'pg_proc') as marker")->marker;

        $this->assertSame(BroadcastSchema::MARKER, $marker());

        // A function of another origin (the Supabase Realtime server) is replaced by sync.
        DB::unprepared("create or replace function realtime.send(payload jsonb, event text, topic text, private boolean default true) returns void language plpgsql as 'begin end'; comment on function realtime.send(jsonb, text, text, boolean) is null;");
        $this->assertNull($marker());

        $this->artisan('realtime:sync')->assertSuccessful();
        $this->assertSame(BroadcastSchema::MARKER, $marker());
        $this->assertSame(1, $this->send('orders.1') > 0 ? DB::table('realtime_broadcasts')->count() : 0);
    }
}
