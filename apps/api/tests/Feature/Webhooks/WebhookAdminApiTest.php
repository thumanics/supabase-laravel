<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Webhooks\Models\Webhook;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;

/**
 * /api/webhooks: administrators only, URL policy (anti-SSRF), published
 * tables only, secret shown once, delivery history and replay; the tables
 * are out of reach of a non-admin role under RLS.
 */
class WebhookAdminApiTest extends WebhookTestCase
{
    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Notes to CRM',
            'table' => self::NOTES,
            'events' => ['insert', 'update'],
            'url' => self::URL,
            'headers' => ['X-Api-Key' => 'abc'],
        ], $overrides);
    }

    public function test_an_administrator_creates_a_webhook_and_sees_the_secret_once(): void
    {
        $this->actingAsAdmin();

        $response = $this->postJson('/api/webhooks', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.table', self::NOTES)
            ->assertJsonPath('data.events', ['insert', 'update'])
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.headers.X-Api-Key', 'abc');

        $secret = $response->json('data.secret');
        $this->assertIsString($secret);
        $this->assertSame(64, strlen($secret));

        $id = $response->json('data.id');
        $this->getJson("/api/webhooks/{$id}")->assertOk()->assertJsonMissingPath('data.secret');
        $this->getJson('/api/webhooks')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.secret');

        // Encrypted at rest: the column never holds the secret in clear.
        $stored = (string) DB::table('webhooks')->where('id', $id)->value('secret');
        $this->assertNotSame($secret, $stored);
        $this->assertSame($secret, Webhook::query()->findOrFail($id)->secret);
    }

    public function test_a_member_and_a_guest_are_refused(): void
    {
        $this->getJson('/api/webhooks')->assertUnauthorized();

        Sanctum::actingAs($this->makeUser('user'));
        $this->getJson('/api/webhooks')->assertForbidden();
        $this->postJson('/api/webhooks', $this->payload())->assertForbidden();
        $this->assertSame(0, Webhook::query()->count());
    }

    public function test_the_url_must_be_https_and_public(): void
    {
        $this->actingAsAdmin();

        foreach ([
            'http://hooks.example.com/x' => 'https',
            'https://user:pw@hooks.example.com/x' => 'credentials',
            'https://127.0.0.1/x' => 'private',
            'https://10.1.2.3/x' => 'private',
            'https://169.254.169.254/latest/meta-data' => 'private',
            'https://[::1]/x' => 'private',
            'https://[::ffff:192.168.0.1]/x' => 'private',
            'https://100.64.0.1/x' => 'private',
            'https://127.1/x' => 'canonical',
            'https://0x7f.0.0.1/x' => 'canonical',
            'https://0177.0.0.1/x' => 'canonical',
            'https://localhost/x' => 'public domain',
            'https://minio/x' => 'public domain',
            'https://redis.internal/x' => 'public domain',
            'ftp://hooks.example.com/x' => 'http or https',
            'not a url' => 'absolute',
        ] as $url => $reason) {
            $this->postJson('/api/webhooks', $this->payload(['url' => $url]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['url']);
            $this->assertStringContainsStringIgnoringCase($reason, (string) $this->postJson('/api/webhooks', $this->payload(['url' => $url]))->json('errors.url.0'), $url);
        }

        $this->assertSame(0, Webhook::query()->count());

        config(['webhooks.url.require_https' => false, 'webhooks.url.allow_private' => true]);
        $this->postJson('/api/webhooks', $this->payload(['url' => 'http://127.0.0.1:8080/x']))->assertCreated();
    }

    public function test_the_table_must_be_published_and_the_events_captured(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/webhooks', $this->payload(['table' => 'users']))
            ->assertUnprocessable()->assertJsonValidationErrors(['table']);
        $this->postJson('/api/webhooks', $this->payload(['events' => ['truncate']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['events.0']);
        $this->postJson('/api/webhooks', $this->payload(['events' => []]))
            ->assertUnprocessable()->assertJsonValidationErrors(['events']);
        $this->postJson('/api/webhooks', $this->payload(['headers' => ['X-Webhook-Signature' => 'spoof']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['headers']);
        $this->postJson('/api/webhooks', $this->payload(['headers' => ['Bad Name' => 'x']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['headers']);

        $this->publishNotes(['events' => ['insert']]);
        $this->postJson('/api/webhooks', $this->payload(['events' => ['insert', 'delete']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['events']);
        $this->postJson('/api/webhooks', $this->payload(['events' => ['insert']]))->assertCreated();
    }

    public function test_update_delete_and_secret_rotation(): void
    {
        $this->actingAsAdmin();
        $webhook = $this->createWebhook();

        $this->putJson("/api/webhooks/{$webhook->id}", ['enabled' => false, 'headers' => null, 'name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.name', 'Renamed')
            ->assertJsonPath('data.url', self::URL)
            ->assertJsonMissingPath('data.secret');

        $this->putJson("/api/webhooks/{$webhook->id}", ['url' => 'http://hooks.example.com/x'])
            ->assertUnprocessable()->assertJsonValidationErrors(['url']);

        $this->putJson("/api/webhooks/{$webhook->id}", ['secret' => 'a-brand-new-secret-value'])
            ->assertOk()->assertJsonPath('data.secret', 'a-brand-new-secret-value');
        $this->assertSame('a-brand-new-secret-value', $webhook->fresh()?->secret);

        $this->deleteJson("/api/webhooks/{$webhook->id}")->assertNoContent();
        $this->assertSame(0, Webhook::query()->count());
    }

    public function test_the_delivery_history_is_listed_and_a_delivery_can_be_replayed(): void
    {
        Http::fake([self::URL => Http::sequence()->push('down', 500)->push('ok', 200)->push('ok again', 200)]);
        config(['webhooks.delivery.max_attempts' => 1]);
        $admin = $this->actingAsAdmin();
        $webhook = $this->createWebhook();
        $this->insertNote($admin, 'history');
        Realtime::drain();

        $list = $this->getJson("/api/webhooks/{$webhook->id}/deliveries")->assertOk();
        $this->assertCount(1, $list->json('data'));
        $this->assertSame('failed', $list->json('data.0.status'));
        $this->assertSame(500, $list->json('data.0.response_status'));
        $this->assertArrayNotHasKey('payload', $list->json('data.0'));
        $deliveryId = $list->json('data.0.id');

        $this->getJson("/api/webhooks/{$webhook->id}/deliveries/{$deliveryId}")
            ->assertOk()
            ->assertJsonPath('data.payload.type', 'INSERT')
            ->assertJsonPath('data.response_body', 'down');

        $this->postJson("/api/webhooks/{$webhook->id}/deliveries/{$deliveryId}/replay")
            ->assertAccepted()
            ->assertJsonPath('data.manual', true)
            ->assertJsonPath('data.attempt', 2)
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.response_status', 200);

        Http::assertSentCount(2);
        $this->assertSame(2, WebhookDelivery::query()->where('event_id', $list->json('data.0.event_id'))->count());
        $this->getJson("/api/webhooks/{$webhook->id}/deliveries?status=succeeded")->assertOk()->assertJsonCount(1, 'data');

        $other = $this->createWebhook(['name' => 'Other']);
        $this->getJson("/api/webhooks/{$other->id}/deliveries/{$deliveryId}")->assertNotFound();
    }

    public function test_the_tables_are_readable_by_administrators_only_under_rls(): void
    {
        $webhook = $this->createWebhook();
        $member = $this->makeUser('user');
        $admin = $this->admin();

        $countAs = static fn ($user): int => (int) Rls::asUser($user, static fn (): int => (int) DB::table('webhooks')->count());

        $this->assertSame(0, $countAs($member));
        $this->assertSame(1, $countAs($admin));
        $this->assertSame(0, Rls::asUser($member, static fn (): int => (int) DB::table('webhook_deliveries')->count()));
        try {
            Rls::asAnonymous(static fn (): int => (int) DB::table('webhooks')->count());
            $this->fail('anon has no privilege on webhooks');
        } catch (QueryException $exception) {
            $this->assertSame('42501', $exception->getCode(), 'permission denied');
        }

        Rls::asUser($member, static function () use ($webhook): void {
            DB::table('webhooks')->where('id', $webhook->id)->update(['enabled' => false]);
        });
        $this->assertTrue($webhook->fresh()?->enabled, 'a member cannot alter a webhook');
    }
}
