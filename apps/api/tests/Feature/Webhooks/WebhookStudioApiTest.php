<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;

/**
 * The two endpoints the administration screen adds to /api/webhooks: the
 * tables a webhook can listen to and the test delivery. Administrators only.
 */
class WebhookStudioApiTest extends WebhookTestCase
{
    public function test_a_member_and_a_guest_are_refused(): void
    {
        $webhook = $this->createWebhook();
        Http::fake();

        $this->getJson('/api/webhooks/tables')->assertUnauthorized();
        $this->postJson("/api/webhooks/{$webhook->id}/test")->assertUnauthorized();

        Sanctum::actingAs($this->makeUser('user'));
        $this->getJson('/api/webhooks/tables')->assertForbidden();
        $this->postJson("/api/webhooks/{$webhook->id}/test")->assertForbidden();

        Http::assertNothingSent();
        $this->assertSame(0, WebhookDelivery::query()->count());
    }

    public function test_an_administrator_lists_the_published_tables_with_their_events(): void
    {
        $this->actingAsAdmin();

        $tables = $this->getJson('/api/webhooks/tables')->assertOk()->json('data');

        $notes = collect($tables)->firstWhere('table', self::NOTES);
        $this->assertNotNull($notes);
        $this->assertEqualsCanonicalizing(['insert', 'update', 'delete'], $notes['events']);
    }

    public function test_a_test_delivery_is_signed_sent_now_and_recorded_as_manual(): void
    {
        Http::fake([self::URL => Http::response('pong', 200)]);
        $this->actingAsAdmin();
        $webhook = $this->createWebhook(['events' => ['update']]);

        $this->postJson("/api/webhooks/{$webhook->id}/test")
            ->assertAccepted()
            ->assertJsonPath('data.manual', true)
            ->assertJsonPath('data.type', 'UPDATE')
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.response_status', 200)
            ->assertJsonPath('data.payload.test', true)
            ->assertJsonPath('data.payload.table', self::NOTES);

        Http::assertSent(static fn (Request $request): bool => $request->url() === self::URL
            && $request->hasHeader('X-Webhook-Signature')
            && $request['test'] === true
            && $request['old_record'] === null);

        $this->getJson("/api/webhooks/{$webhook->id}/deliveries")->assertOk()->assertJsonCount(1, 'data');

        // The history is filtered by period (created_at).
        $tomorrow = urlencode(now()->addDay()->toIso8601String());
        $yesterday = urlencode(now()->subDay()->toIso8601String());
        $this->getJson("/api/webhooks/{$webhook->id}/deliveries?from={$tomorrow}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/webhooks/{$webhook->id}/deliveries?from={$yesterday}&to={$tomorrow}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/webhooks/{$webhook->id}/deliveries?from=not-a-date")->assertStatus(422)->assertJsonValidationErrors(['from']);
    }

    public function test_a_disabled_webhook_refuses_the_test_delivery(): void
    {
        Http::fake();
        $this->actingAsAdmin();
        $webhook = $this->createWebhook(['enabled' => false]);

        $this->postJson("/api/webhooks/{$webhook->id}/test")
            ->assertAccepted()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error', 'The webhook is disabled.');

        Http::assertNothingSent();
    }

    public function test_the_test_delivery_is_throttled(): void
    {
        Http::fake([self::URL => Http::response('pong', 200)]);
        $this->actingAsAdmin();
        $webhook = $this->createWebhook();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson("/api/webhooks/{$webhook->id}/test")->assertAccepted();
        }

        $this->postJson("/api/webhooks/{$webhook->id}/test")->assertStatus(429);
        Http::assertSentCount(10);
    }

    public function test_a_failed_test_delivery_is_not_retried(): void
    {
        Http::fake([self::URL => Http::response('down', 500)]);
        $this->actingAsAdmin();
        $webhook = $this->createWebhook();

        $this->postJson("/api/webhooks/{$webhook->id}/test")
            ->assertAccepted()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.response_status', 500);

        Http::assertSentCount(1);
        $this->assertSame(1, WebhookDelivery::query()->count());
    }
}
