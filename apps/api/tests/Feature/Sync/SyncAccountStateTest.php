<?php

declare(strict_types=1);

namespace Tests\Feature\Sync;

use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Step 6: a device that comes back after the account changed (blocked, banned,
 * signed out elsewhere, deleted, a permission taken away) is refused cleanly by
 * every synchronisation endpoint, and the refusal says WHY in a machine-readable
 * `reason`. Nothing is applied, ledgered or reserved by a refused request.
 */
class SyncAccountStateTest extends OfflineWriteTestCase
{
    /**
     * One answer per endpoint. A banned account has its credential dropped by the
     * first refusal (as in production), so `$as` signs the test caller in again.
     *
     * @return array<string, TestResponse>
     */
    private function everyEndpoint(Category $category, ?User $as = null): array
    {
        $again = function () use ($as): void {
            if ($as !== null) {
                Sanctum::actingAs($as);
            }
        };
        $again();
        $pull = $this->pull('categories');
        $again();
        $push = $this->push([$this->updateOf('categories', $category->id, ['name' => 'sync-test-hijacked'], ['name' => $category->name])]);
        $again();

        return ['pull' => $pull, 'push' => $push, 'reserve' => $this->reserve('categories', 3)];
    }

    private function assertNothingKept(Category $category, int $mark): void
    {
        $this->assertSame($category->name, Category::query()->findOrFail($category->id)->name, 'nothing was applied');
        $this->assertSame(0, DB::table('sync_mutations')->count(), 'nothing was ledgered');
        $this->assertSame(0, DB::table('sync_id_blocks')->count(), 'nothing was reserved');
        $this->assertSame($mark, $this->lastSequenceValue(), 'the sequence did not move');
    }

    public function test_a_blocked_account_is_refused_everywhere_with_the_reason_blocked(): void
    {
        $user = $this->actingAsUser('admin');
        $category = $this->category('blocked');
        $mark = $this->lastSequenceValue();
        $user->blockUser();

        foreach ($this->everyEndpoint($category) as $name => $response) {
            $response->assertStatus(403)
                ->assertJsonPath('code', '42501')
                ->assertJsonPath('reason', 'blocked')
                ->assertHeader('X-Sync-Refusal', 'blocked');
            $this->assertStringContainsString('is_blocked', (string) $response->json('details'), $name);
        }
        $this->assertNothingKept($category, $mark);
    }

    public function test_a_banned_account_is_refused_everywhere_with_the_reason_banned_and_its_end(): void
    {
        $user = $this->actingAsUser('admin');
        $category = $this->category('banned');
        $mark = $this->lastSequenceValue();
        $until = now()->addHours(2);
        $user->forceFill(['banned_until' => $until])->save();

        foreach ($this->everyEndpoint($category, $user) as $response) {
            $response->assertStatus(403)
                ->assertJsonPath('reason', 'banned')
                ->assertHeader('X-Sync-Refusal', 'banned');
            $this->assertSame($until->toIso8601String(), $response->json('banned_until'));
        }
        $this->assertNothingKept($category, $mark);
    }

    public function test_a_signed_out_or_deleted_account_gets_401_signed_out(): void
    {
        $category = $this->category('signed-out');
        $mark = $this->lastSequenceValue();

        // No credential any more (a revoked or expired session, signed out elsewhere).
        foreach ($this->everyEndpoint($category) as $response) {
            $response->assertStatus(401)->assertJsonPath('reason', 'signed_out')->assertHeader('X-Sync-Refusal', 'signed_out');
        }

        // A token whose account was deleted.
        $user = $this->makeUser('admin');
        $token = $user->createToken('device')->plainTextToken;
        User::query()->whereKey($user->id)->delete();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $response = $this->withToken($token)->getJson('/sync/v1/pull?tables=categories');
        $response->assertStatus(401)->assertJsonPath('reason', 'signed_out');

        $this->assertNothingKept($category, $mark);
    }

    public function test_a_table_whose_permission_was_taken_away_is_forbidden_and_the_others_still_work(): void
    {
        $this->actingAsUser('user');

        $this->pull(self::LOCKED)->assertStatus(403)->assertJsonPath('code', '42501')->assertJsonPath('reason', 'forbidden');
        // A table that was never allowed is not "forbidden by a reduction": its refusal carries no such reason.
        $this->pull('categories')->assertOk();
    }

    public function test_a_second_factor_step_is_not_reported_as_a_refusal_reason(): void
    {
        $user = $this->actingAsUser('admin');
        // The OTP gate answers 403 {otp_required: true}.
        $user->forceFill(['otp_enabled' => true])->save();

        $response = $this->pull('categories');
        if ($response->status() === 403) {
            $this->assertArrayNotHasKey('reason', $response->json());
        } else {
            $response->assertOk();
        }
    }

    public function test_a_refusal_never_leaks_through_a_response_that_is_not_a_refusal(): void
    {
        $this->actingAsUser('admin');

        $this->assertArrayNotHasKey('reason', $this->pull('categories')->assertOk()->json());
        Sanctum::actingAs($this->makeUser('admin'));
        $this->assertNull($this->pull('categories')->assertOk()->headers->get('X-Sync-Refusal'));
    }
}
