<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\GenerateLinkController;
use App\Models\User;
use App\Notifications\sendEmailNotification;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A verification link proves ONE address of ONE account, once. Before, the
 * signed link carried a random uuid and an arbitrary hash and the account was
 * found by its id alone: the link an account received for its own address
 * could be replayed after it changed its address to somebody else's, which
 * marked that address verified (then an SSO or magic-link sign-in of the real
 * owner landed in the attacker's account).
 */
class EmailVerificationLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_link_verifies_the_address_it_was_sent_to(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'mine@example.test']);

        $this->getJson($this->linkSentTo($user))->assertOk()->assertJsonPath('email_verified', true);

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_a_link_replayed_after_a_change_of_address_does_not_verify_the_new_one(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'attacker@example.test']);
        $link = $this->linkSentTo($user);

        $this->getJson($link)->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);

        Notification::fake();
        Sanctum::actingAs($user->fresh());
        $user->fresh()->update(['email' => 'victim@corp.test']);
        $this->assertNull($user->fresh()->email_verified_at);

        $this->getJson($link)->assertStatus(400);

        $this->assertNull($user->fresh()->email_verified_at, 'the address of somebody else is never verified by an older link');
    }

    public function test_a_link_that_was_never_used_dies_with_the_address_it_was_sent_to(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'first@example.test']);
        $link = $this->linkSentTo($user);

        Notification::fake();
        Sanctum::actingAs($user);
        $user->update(['email' => 'second@example.test']);
        $this->getJson($link)->assertStatus(400);
        $this->assertNull($user->fresh()->email_verified_at);

        // Back to the first address: the old link stays dead (the nonce changed).
        $user->update(['email' => 'first@example.test']);
        $this->getJson($link)->assertStatus(400);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_a_link_is_bound_to_the_address_even_when_the_nonce_is_the_same(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'first@example.test']);
        $link = $this->linkSentTo($user);

        // An address changed without the model (no nonce rotation): the hash alone refuses.
        User::query()->whereKey($user->getKey())->update(['email' => 'other@example.test']);

        $this->getJson($link)->assertStatus(400);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_a_link_works_once(): void
    {
        $user = User::factory()->unverified()->create();
        $link = $this->linkSentTo($user);

        $this->getJson($link)->assertOk();
        User::query()->whereKey($user->getKey())->update(['email_verified_at' => null]);

        $this->getJson($link)->assertStatus(400);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_the_account_is_never_found_by_its_id_alone(): void
    {
        $user = User::factory()->unverified()->create();
        $user->forceFill(['uuid' => (string) Str::uuid(), 'email_verification_nonce' => Str::random(40)])->save();

        // What the generator signed before: a random value and an arbitrary hash.
        $forged = GenerateLinkController::generateEmailVerificationFrontendUrl($user->id, sha1('anything'), (string) Str::uuid(), Carbon::now()->addHour());
        $this->getJson($this->backend($forged))->assertStatus(400);

        // The right nonce with the hash of another address.
        $forged = GenerateLinkController::generateEmailVerificationFrontendUrl($user->id, sha1('victim@corp.test'), $user->email_verification_nonce, Carbon::now()->addHour());
        $this->getJson($this->backend($forged))->assertStatus(400);

        // The uuid of the account (public: the `sub` of its tokens with AUTH_JWT_SUBJECT=uuid) opens nothing.
        $forged = GenerateLinkController::generateEmailVerificationFrontendUrl($user->id, sha1($user->email), $user->uuid, Carbon::now()->addHour());
        $this->getJson($this->backend($forged))->assertStatus(400);

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_an_account_without_nonce_gets_one_with_its_link(): void
    {
        $user = User::factory()->unverified()->create();
        $this->assertNull($user->fresh()->email_verification_nonce);

        $link = $this->linkSentTo($user);
        $this->assertNotNull($user->fresh()->email_verification_nonce);
        $this->assertNull($user->fresh()->uuid, 'the link does not touch the uuid');

        $this->getJson($link)->assertOk();

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    /**
     * The uuid is the identity of the account (the `sub` of its tokens with
     * AUTH_JWT_SUBJECT=uuid, the owner of its rows): a link that is used, or
     * a change of address, never replaces it.
     */
    public function test_the_uuid_of_the_account_never_changes(): void
    {
        $uuid = (string) Str::uuid();
        $user = User::factory()->unverified()->create(['email' => 'first@example.test']);
        $user->forceFill(['uuid' => $uuid])->save();

        $link = $this->linkSentTo($user);
        $nonce = $user->fresh()->email_verification_nonce;
        $this->assertSame($uuid, $user->fresh()->uuid);

        $this->getJson($link)->assertOk();
        $this->assertSame($uuid, $user->fresh()->uuid, 'a used link leaves the uuid alone');
        $this->assertNotSame($nonce, $user->fresh()->email_verification_nonce, 'the nonce is the part that is spent');

        Notification::fake();
        Sanctum::actingAs($user->fresh());
        $nonce = $user->fresh()->email_verification_nonce;
        $user->fresh()->update(['email' => 'second@example.test']);
        $this->assertSame($uuid, $user->fresh()->uuid, 'a change of address leaves the uuid alone');
        $this->assertNotSame($nonce, $user->fresh()->email_verification_nonce);
    }

    public function test_the_nonce_is_never_served_nor_mass_assigned(): void
    {
        $user = User::factory()->unverified()->create();
        $this->linkSentTo($user);
        $nonce = $user->fresh()->email_verification_nonce;

        $this->assertArrayNotHasKey('email_verification_nonce', $user->fresh()->toArray());

        $user->fresh()->update(['email_verification_nonce' => 'chosen']);
        $this->assertSame($nonce, $user->fresh()->email_verification_nonce);
    }

    public function test_the_link_sent_after_a_change_of_address_verifies_the_new_one(): void
    {
        $user = User::factory()->create(['email' => 'old@example.test']);
        $old = $this->backend(GenerateLinkController::emailVerificationUrl($user));

        Sanctum::actingAs($user);
        $user->update(['email' => 'new@example.test']);
        $this->assertNull($user->fresh()->email_verified_at);

        // The link the mail of the new address carries.
        $html = (string) (new VerifyEmailNotification)->toMail($user->fresh())->viewData['html'];
        $this->assertSame(1, preg_match('#href="([^"]*/email/verify/[^"]*)"#', $html, $found), 'the mail carries a verification link');
        $link = $this->backend(html_entity_decode($found[1]));

        $this->getJson($old)->assertStatus(400);
        $this->assertNull($user->fresh()->email_verified_at);

        $this->getJson($link)->assertOk()->assertJsonPath('email_verified', true);
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    /**
     * The URL the account receives (resend endpoint), as the API serves it.
     */
    private function linkSentTo(User $user): string
    {
        Notification::fake();

        GenerateLinkController::sendEmailVerify($user, 'fr');

        $url = null;
        Notification::assertSentTo($user, sendEmailNotification::class, function (sendEmailNotification $notification) use (&$url): bool {
            $url = (string) $notification->verificationUrl;

            return true;
        });

        return $this->backend((string) $url);
    }

    /**
     * The front receives the link and calls the API with the same path and query.
     */
    private function backend(string $frontendUrl): string
    {
        return str_replace((string) config('app.url_frontend'), (string) config('app.url_api'), $frontendUrl);
    }
}
