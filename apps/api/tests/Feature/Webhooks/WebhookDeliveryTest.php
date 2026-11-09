<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Webhooks\Delivery\WebhookDeliverer;
use SupabaseLaravel\Webhooks\Jobs\DeliverWebhook;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;
use SupabaseLaravel\Webhooks\Support\Signature;

/**
 * A committed change of a published table becomes one signed HTTP POST per
 * webhook listening to it, retried with backoff, recorded in the history.
 */
class WebhookDeliveryTest extends WebhookTestCase
{
    public function test_an_insert_is_delivered_as_a_signed_supabase_shaped_post(): void
    {
        Http::fake([self::URL => Http::response('ok', 200)]);
        $webhook = $this->createWebhook();
        $owner = $this->makeUser();
        $id = $this->insertNote($owner, 'Hello', 'shh');

        $this->assertSame(1, Realtime::drain());

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($id, $owner, $webhook): bool {
            $body = $request->body();
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(self::URL, $request->url());
            $this->assertSame('application/json', $request->header('Content-Type')[0]);
            $this->assertSame('INSERT', $payload['type']);
            $this->assertSame(self::NOTES, $payload['table']);
            $this->assertSame('public', $payload['schema']);
            $this->assertEquals(['id' => $id, 'user_id' => $owner->id, 'title' => 'Hello', 'secret' => 'shh'], $payload['record']);
            $this->assertNull($payload['old_record']);
            $this->assertSame('INSERT', $request->header('X-Webhook-Event')[0]);
            $this->assertSame(self::NOTES, $request->header('X-Webhook-Table')[0]);
            $this->assertSame('1', $request->header('X-Webhook-Attempt')[0]);

            // The receiver recomputes HMAC-SHA256(secret, "t.body") over the raw body.
            $header = $request->header('X-Webhook-Signature')[0];
            $this->assertTrue(Signature::verify(self::SECRET, $body, $header));
            $this->assertFalse(Signature::verify(self::SECRET, $body.' ', $header), 'a tampered body fails');
            $this->assertFalse(Signature::verify('other-secret', $body, $header), 'another secret fails');
            $this->assertFalse(Signature::verify(self::SECRET, $body, $header, 300, time() + 3600), 'an old signature fails');
            $this->assertSame($webhook->id, WebhookDelivery::query()->where('event_id', $request->header('X-Webhook-Id')[0])->value('webhook_id'));

            return true;
        });

        $delivery = WebhookDelivery::query()->sole();
        $this->assertSame(WebhookDelivery::SUCCEEDED, $delivery->status);
        $this->assertSame(200, $delivery->response_status);
        $this->assertSame('ok', $delivery->response_body);
        $this->assertNotNull($delivery->duration_ms);
        $this->assertNotNull($delivery->completed_at);
        $this->assertSame(1, $delivery->attempt);
        $this->assertFalse($delivery->manual);
    }

    public function test_update_and_delete_carry_the_old_record_key(): void
    {
        Http::fake();
        $this->createWebhook();
        $owner = $this->makeUser();
        $id = $this->insertNote($owner, 'v1');
        Realtime::drain();
        Http::assertSentCount(1);

        DB::table(self::NOTES)->where('id', $id)->update(['title' => 'v2']);
        DB::table(self::NOTES)->where('id', $id)->delete();
        $this->assertSame(2, Realtime::drain());

        Http::assertSentCount(3);
        Http::assertSent(function (Request $request) use ($id): bool {
            $payload = $request->data();

            return $payload['type'] === 'UPDATE' && $payload['record']['title'] === 'v2' && $payload['old_record'] === ['id' => $id];
        });
        Http::assertSent(function (Request $request) use ($id): bool {
            $payload = $request->data();

            return $payload['type'] === 'DELETE' && $payload['record'] === null && $payload['old_record'] === ['id' => $id];
        });
    }

    public function test_events_the_webhook_does_not_listen_to_are_not_delivered(): void
    {
        Http::fake();
        $this->createWebhook(['events' => ['insert']]);
        $owner = $this->makeUser();
        $id = $this->insertNote($owner, 'v1');
        Realtime::drain();
        Http::assertSentCount(1);

        DB::table(self::NOTES)->where('id', $id)->update(['title' => 'v2']);
        $this->assertSame(1, Realtime::drain(), 'the change is still broadcast');

        Http::assertSentCount(1);
        $this->assertSame(1, WebhookDelivery::query()->count());
    }

    public function test_a_table_without_webhook_triggers_nothing(): void
    {
        Http::fake();
        $this->createWebhook(['table' => self::NOTES, 'url' => 'https://hooks.example.com/notes']);
        $this->setPublications([self::NOTES => ['visibility' => 'row'], 'categories' => ['visibility' => 'table']]);
        Realtime::publish('categories');

        DB::table('categories')->insert(['name' => 'Webhook-free', 'slug' => 'webhook-free', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, Realtime::drain());

        Http::assertNothingSent();
        $this->assertSame(0, WebhookDelivery::query()->count());
    }

    public function test_a_rolled_back_write_fires_no_webhook(): void
    {
        Http::fake();
        $this->createWebhook();
        $owner = $this->makeUser();

        try {
            DB::transaction(function () use ($owner): void {
                $this->insertNote($owner, 'never committed');

                throw new RuntimeException('abort');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, Realtime::drain());
        Http::assertNothingSent();
        $this->assertSame(0, WebhookDelivery::query()->count());
    }

    public function test_a_disabled_webhook_receives_nothing(): void
    {
        Http::fake();
        $this->createWebhook(['enabled' => false]);
        $this->insertNote($this->makeUser(), 'quiet');

        $this->assertSame(1, Realtime::drain());

        Http::assertNothingSent();
        $this->assertSame(0, WebhookDelivery::query()->count());
    }

    public function test_a_failed_delivery_is_retried_with_backoff_until_it_succeeds(): void
    {
        Http::fake([self::URL => Http::sequence()->push('down', 503)->push('ok', 200)]);
        $this->createWebhook();
        $this->insertNote($this->makeUser(), 'retry me');

        Realtime::drain();

        Http::assertSentCount(2);
        $attempts = WebhookDelivery::query()->orderBy('attempt')->get();
        $this->assertCount(2, $attempts);
        $this->assertSame([1, 2], $attempts->pluck('attempt')->all());
        $this->assertSame($attempts[0]->event_id, $attempts[1]->event_id);
        $this->assertSame(WebhookDelivery::FAILED, $attempts[0]->status);
        $this->assertSame(503, $attempts[0]->response_status);
        $this->assertSame('HTTP 503', $attempts[0]->error);
        $this->assertSame(WebhookDelivery::SUCCEEDED, $attempts[1]->status);
        $this->assertSame(200, $attempts[1]->response_status);
        $this->assertSame($attempts[0]->payload, $attempts[1]->payload);
    }

    public function test_retries_stop_after_max_attempts(): void
    {
        Http::fake([self::URL => Http::response('down', 500)]);
        $this->createWebhook();
        $this->insertNote($this->makeUser(), 'exhausted');

        Realtime::drain();

        Http::assertSentCount(3);
        $this->assertSame(3, WebhookDelivery::query()->where('status', WebhookDelivery::FAILED)->count());
        $this->assertSame(0, WebhookDelivery::query()->where('status', WebhookDelivery::PENDING)->count());
    }

    public function test_a_connection_error_counts_as_a_failed_attempt(): void
    {
        Http::fake([self::URL => Http::sequence()->pushFailedConnection()->push('ok', 200)]);
        $this->createWebhook();
        $this->insertNote($this->makeUser(), 'flaky network');

        Realtime::drain();

        $attempts = WebhookDelivery::query()->orderBy('attempt')->get();
        $this->assertCount(2, $attempts);
        $this->assertSame(WebhookDelivery::FAILED, $attempts[0]->status);
        $this->assertNull($attempts[0]->response_status);
        $this->assertStringContainsString('ConnectionException', (string) $attempts[0]->error);
        $this->assertSame(WebhookDelivery::SUCCEEDED, $attempts[1]->status);
    }

    public function test_the_retry_is_queued_with_the_backoff_delay(): void
    {
        config(['webhooks.delivery.backoff' => [10, 60]]);
        Http::fake([self::URL => Http::response('down', 500)]);
        $this->createWebhook();
        $this->insertNote($this->makeUser(), 'later');

        Queue::fake();
        app(WebhookDeliverer::class)->deliver(
            (int) WebhookDelivery::query()->value('id') ?: $this->firstPendingAfterDrain(),
        );

        Queue::assertPushed(DeliverWebhook::class, static fn (DeliverWebhook $job): bool => (int) $job->delay === 10);
        $next = WebhookDelivery::query()->where('status', WebhookDelivery::PENDING)->sole();
        $this->assertSame(2, $next->attempt);
        $this->assertEqualsWithDelta(now()->addSeconds(10)->timestamp, $next->scheduled_at->timestamp, 2);
    }

    public function test_the_url_is_checked_again_before_each_delivery(): void
    {
        Http::fake();
        $webhook = $this->createWebhook();
        // An address that became private since the webhook was saved (DNS
        // change, policy tightened): refused without a request, not retried.
        $webhook->forceFill(['url' => 'https://169.254.169.254/latest/meta-data'])->save();
        $this->insertNote($this->makeUser(), 'ssrf');

        Realtime::drain();

        Http::assertNothingSent();
        $delivery = WebhookDelivery::query()->sole();
        $this->assertSame(WebhookDelivery::FAILED, $delivery->status);
        $this->assertStringContainsString('URL refused', (string) $delivery->error);
    }

    public function test_pruning_deletes_old_finished_deliveries_only(): void
    {
        Http::fake();
        $this->createWebhook();
        $this->insertNote($this->makeUser(), 'old');
        Realtime::drain();
        WebhookDelivery::query()->update(['created_at' => now()->subDays(40)]);
        $pending = WebhookDelivery::query()->sole()->replicate();
        $pending->forceFill(['status' => WebhookDelivery::PENDING, 'attempt' => 2])->save();

        $this->artisan('webhooks:prune')->assertSuccessful();

        $this->assertSame(1, WebhookDelivery::query()->count());
        $this->assertSame(WebhookDelivery::PENDING, WebhookDelivery::query()->sole()->status);
    }

    public function test_the_sweep_requeues_the_stale_pending_deliveries_only(): void
    {
        Http::fake([self::URL => Http::response('ok', 200)]);
        $this->createWebhook();
        $this->insertNote($this->makeUser(), 'lost job');
        $this->insertNote($this->makeUser(), 'fresh job');

        // The jobs are queued but never run: the worker died.
        Queue::fake();
        Realtime::drain();
        Queue::assertPushed(DeliverWebhook::class, 2);
        [$stale, $fresh] = WebhookDelivery::query()->orderBy('id')->get();
        $stale->forceFill(['scheduled_at' => now()->subMinutes(20)])->save();

        Queue::fake();
        $this->artisan('webhooks:sweep')->expectsOutputToContain('1 pending')->assertSuccessful();

        Queue::assertPushed(DeliverWebhook::class, 1);
        Queue::assertPushed(DeliverWebhook::class, static fn (DeliverWebhook $job): bool => $job->deliveryId === $stale->id);
        $this->assertEqualsWithDelta(now()->timestamp, $stale->fresh()->scheduled_at->timestamp, 2);
        $this->assertSame(WebhookDelivery::PENDING, $stale->fresh()->status);

        // Re-queued just now: the next sweep leaves it alone.
        Queue::fake();
        $this->artisan('webhooks:sweep')->expectsOutputToContain('0 pending')->assertSuccessful();
        Queue::assertNothingPushed();

        // --minutes overrides the configured delay (floored to one minute).
        $fresh->forceFill(['scheduled_at' => now()->subMinutes(2)])->save();
        $stale->forceFill(['scheduled_at' => now()->subMinutes(2)])->save();
        Queue::fake();
        $this->artisan('webhooks:sweep', ['--minutes' => 1])->assertSuccessful();
        Queue::assertPushed(DeliverWebhook::class, 2);

        // The re-queued job delivers the row as usual.
        app(WebhookDeliverer::class)->deliver($stale->id);
        Http::assertSentCount(1);
        $this->assertSame(WebhookDelivery::SUCCEEDED, $stale->fresh()->status);
        $this->assertSame(WebhookDelivery::PENDING, $fresh->fresh()->status);
    }

    private function firstPendingAfterDrain(): int
    {
        Realtime::drain();

        return (int) WebhookDelivery::query()->where('status', WebhookDelivery::PENDING)->value('id');
    }
}
