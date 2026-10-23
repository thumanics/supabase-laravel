<?php

declare(strict_types=1);

namespace Tests\Feature\Realtime;

use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;
use Tests\Feature\Rest\RestTestCase;

/**
 * Blocking an account, whatever the path, forgets its realtime table
 * subscriptions at once (SubscriptionStore::forgetUser): a blocked account
 * must not keep a live subscription until its TTL. The listener refuses an
 * inactive account on every broadcast anyway (ChangeBroadcastTest).
 */
class BlockedAccountSubscriptionTest extends RestTestCase
{
    private const TABLE = 'realtime_notes';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Queue::fake();
    }

    public function test_blocking_through_the_api_forgets_the_subscriptions_of_the_account(): void
    {
        $target = $this->subscribedUser();
        $other = $this->subscribedUser();
        $this->actingAsUser('admin');

        $this->postJson("/api/users/{$target->slug}/block")->assertOk();

        $this->assertSame([$other->id], app(SubscriptionStore::class)->subscribers(self::TABLE), 'the other subscribers keep theirs');
        $this->assertDatabaseMissing('realtime_subscriptions', ['user_id' => $target->id]);
    }

    public function test_toggling_the_block_forgets_the_subscriptions_when_the_account_ends_up_blocked(): void
    {
        $target = $this->subscribedUser();
        $this->actingAsUser('admin');

        $this->postJson("/api/users/{$target->slug}/toggle-block")->assertOk();

        $this->assertTrue($target->fresh()?->isBlocked());
        $this->assertDatabaseMissing('realtime_subscriptions', ['user_id' => $target->id]);
    }

    public function test_unblocking_keeps_nothing_to_forget_and_refuses_nothing(): void
    {
        $target = $this->subscribedUser(['is_blocked' => true]);
        $this->actingAsUser('admin');

        $this->postJson("/api/users/{$target->slug}/unblock")->assertOk();

        $this->assertFalse($target->fresh()?->isBlocked());
        // Unblocking does not touch the subscriptions: the client re-authorises anyway.
        $this->assertDatabaseHas('realtime_subscriptions', ['user_id' => $target->id]);
    }

    public function test_blocking_through_rest_under_the_user_role_forgets_the_subscriptions_too(): void
    {
        $target = $this->subscribedUser();
        $this->actingAsUser('admin');

        $this->rest('PATCH', "users?id=eq.{$target->id}", [
            'first_name' => $target->first_name,
            'last_name' => $target->last_name,
            'email' => $target->email,
            'is_blocked' => true,
        ])->assertNoContent();

        $this->assertTrue($target->fresh()?->isBlocked());
        $this->assertDatabaseMissing('realtime_subscriptions', ['user_id' => $target->id]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function subscribedUser(array $attributes = []): User
    {
        $user = $this->makeUser('user', ['email_verified_at' => now(), 'otp_enabled' => false] + $attributes);
        app(SubscriptionStore::class)->record($user->id, self::TABLE, "1000.{$user->id}");

        return $user;
    }
}
