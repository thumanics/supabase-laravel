<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Actions;

use Illuminate\Database\ConnectionResolverInterface;
use SupabaseLaravel\Webhooks\Models\Webhook;

class DeleteWebhook
{
    public function __construct(protected ConnectionResolverInterface $db) {}

    /**
     * Deletes the webhook and its history (ON DELETE CASCADE); a pending
     * job of a deleted delivery finds nothing and stops.
     */
    public function handle(Webhook $webhook): void
    {
        $this->db->connection()->transaction(static function () use ($webhook): void {
            $webhook->delete();
        });
    }
}
