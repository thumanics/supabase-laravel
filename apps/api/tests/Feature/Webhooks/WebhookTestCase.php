<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Models\User;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use SupabaseLaravel\Realtime\Events\PostgresChange;
use SupabaseLaravel\Webhooks\Actions\CreateWebhook;
use SupabaseLaravel\Webhooks\Data\WebhookData;
use SupabaseLaravel\Webhooks\Models\Webhook;
use Tests\Feature\Realtime\RealtimeTestCase;

/**
 * Shared fixture of the webhook tests: the published `realtime_notes` table
 * of the realtime tests (owner policy), an administrator, a webhook factory
 * and a strict URL policy (https, no private address, no DNS lookup).
 */
abstract class WebhookTestCase extends RealtimeTestCase
{
    public const URL = 'https://hooks.example.com/notes';

    public const SECRET = 'whsec_test_secret_0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'webhooks.url.require_https' => true,
            'webhooks.url.allow_private' => false,
            'webhooks.url.resolve_dns' => false,
            'webhooks.delivery.backoff' => [0, 0, 0, 0, 0],
            'webhooks.delivery.max_attempts' => 3,
        ]);

        $this->createNotesTable();
        $this->publishNotes();
        Event::fake([PostgresChange::class]);
    }

    protected function admin(): User
    {
        return $this->makeUser('admin');
    }

    protected function actingAsAdmin(): User
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function createWebhook(array $overrides = []): Webhook
    {
        return app(CreateWebhook::class)->handle(WebhookData::fromValidated(array_merge([
            'name' => 'Notes hook',
            'table' => self::NOTES,
            'events' => ['insert', 'update', 'delete'],
            'url' => self::URL,
            'secret' => self::SECRET,
        ], $overrides)));
    }
}
