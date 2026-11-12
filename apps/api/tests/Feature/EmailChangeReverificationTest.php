<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * An account changing its own e-mail address must prove it owns the new one:
 * the address becomes unverified and a verification link is sent to it.
 */
class EmailChangeReverificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_changing_its_own_email_unverifies_the_account_and_sends_a_link(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($user);

        $user->update(['email' => 'new-address@example.test']);

        $this->assertNull($user->fresh()->email_verified_at);
        Notification::assertSentTo($user, VerifyEmailNotification::class);
    }

    public function test_an_address_changed_by_somebody_else_stays_verified(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs(User::factory()->create());

        $user->update(['email' => 'set-by-admin@example.test']);

        $this->assertNotNull($user->fresh()->email_verified_at);
        Notification::assertNotSentTo($user, VerifyEmailNotification::class);
    }

    public function test_another_field_leaves_the_address_verified(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email_verified_at' => now()]);
        Sanctum::actingAs($user);

        $user->update(['first_name' => 'Renamed']);

        $this->assertNotNull($user->fresh()->email_verified_at);
        Notification::assertNotSentTo($user, VerifyEmailNotification::class);
    }
}
