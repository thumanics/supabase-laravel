<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Notifications\InvitationNotification;
use SupabaseLaravel\Auth\Services\InvitationService;
use SupabaseLaravel\Auth\Support\BanDuration;
use SupabaseLaravel\Realtime\Authorization\AccountState;

/**
 * Administration of the accounts (/auth/v1/admin/*, studio "users"):
 * invitation (auth.admin.inviteUserByEmail), device sessions of any user,
 * MFA reset, temporary ban (auth.admin.updateUserById ban_duration).
 */
class AdminUsersTest extends AuthTestCase
{
    public function test_the_admin_endpoints_are_closed_to_everybody_but_recent_administrators(): void
    {
        $target = $this->makeUser();
        $endpoints = [
            ['POST', '/auth/v1/admin/invite', ['email' => 'someone@example.com']],
            ['GET', "/auth/v1/admin/users/{$target->id}/sessions", []],
            ['DELETE', "/auth/v1/admin/users/{$target->id}/sessions", []],
            ['DELETE', "/auth/v1/admin/users/{$target->id}/sessions/00000000-0000-0000-0000-000000000000", []],
            ['POST', "/auth/v1/admin/users/{$target->id}/ban", ['duration' => '1h']],
            ['POST', "/auth/v1/admin/users/{$target->id}/unban", []],
            ['DELETE', "/auth/v1/admin/users/{$target->id}/factors", []],
        ];

        // Anonymous: 401. Ordinary user, by cookie or by token: 403.
        $anonymous = ['jar' => []];
        $browser = $this->browserLogin($this->makeUser());
        $api = $this->tokenDevice($this->tokenLogin($this->makeUser())['token']);

        foreach ($endpoints as [$method, $uri, $body]) {
            $this->send($anonymous, $method, $uri, $body)->assertStatus(401);
            $this->send($browser, $method, $uri, $body)->assertStatus(403);
            $this->send($api, $method, $uri, $body)->assertStatus(403);
        }

        $this->assertDatabaseMissing('users', ['email' => 'someone@example.com']);
        $this->assertNull($target->fresh()->banned_until);

        // An administrator whose login is old: reading stays open, every
        // write asks for a new authentication first.
        $admin = $this->browserLogin($this->makeUser('admin'));
        $this->travel(10)->minutes();

        foreach ($endpoints as [$method, $uri, $body]) {
            $response = $this->send($admin, $method, $uri, $body);

            $method === 'GET'
                ? $response->assertOk()
                : $response->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        }

        $this->send($admin, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->send($admin, 'POST', "/auth/v1/admin/users/{$target->id}/ban", ['duration' => '1h'])->assertOk();
    }

    public function test_an_invitation_creates_an_unconfirmed_account_with_a_single_use_link(): void
    {
        $this->freezeSecond();
        $adminUser = $this->makeUser('admin');
        $admin = $this->browserLogin($adminUser);

        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => 'not-an-email'])->assertStatus(422);
        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => 'guest@example.com', 'role' => 'superuser'])->assertStatus(422);

        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => 'guest@example.com', 'first_name' => 'Ada'])
            ->assertCreated()
            ->assertJsonPath('reinvited', false)
            ->assertJsonPath('user.email', 'guest@example.com')
            ->assertJsonPath('user.invited_by', $adminUser->id);

        $guest = User::query()->where('email', 'guest@example.com')->sole();
        $this->assertNull($guest->email_verified_at);
        $this->assertSame($adminUser->id, (int) $guest->invited_by);
        $this->assertTrue($guest->invited_at->equalTo(now()));
        $this->assertSame('Ada', $guest->first_name);
        $this->assertTrue($guest->hasRole('user'));
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $guest->id, 'event' => 'invite_sent']);
        $this->assertSame(1, Activity::query()->where('event', 'invited')->where('subject_id', $guest->id)->where('causer_id', $adminUser->id)->count());

        $first = $this->invitationToken($guest);

        // Not usable as a magic link, nor with another address.
        $visitor = ['jar' => []];
        $this->send($visitor, 'POST', '/auth/v1/verify', ['type' => 'magiclink', 'token' => $first, 'email' => 'guest@example.com'])->assertStatus(401);
        $this->send($visitor, 'POST', '/auth/v1/verify', ['type' => 'invite', 'token' => $first, 'email' => 'other@example.com'])->assertStatus(401);

        // Inviting again replaces the pending link.
        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => 'guest@example.com', 'role' => 'admin'])
            ->assertOk()
            ->assertJsonPath('reinvited', true);
        $this->assertSame(1, User::query()->where('email', 'guest@example.com')->count());
        $second = $this->invitationToken($guest);
        $this->assertNotSame($first, $second);
        $this->send($visitor, 'POST', '/auth/v1/verify', ['type' => 'invite', 'token' => $first, 'email' => 'guest@example.com'])
            ->assertStatus(401)
            ->assertJsonPath('code', 'invalid_token');

        // A weak password is refused before the link is spent.
        $this->send($visitor, 'POST', '/auth/v1/verify', ['type' => 'invite', 'token' => $second, 'email' => 'guest@example.com', 'password' => 'short'])
            ->assertStatus(422);

        // Accepted: e-mail confirmed, password chosen, session opened.
        $this->send($visitor, 'POST', '/auth/v1/verify', ['type' => 'invite', 'token' => $second, 'email' => 'guest@example.com', 'password' => 'Ch0sen-By-The-Guest!'])
            ->assertOk()
            ->assertJsonPath('user.email', 'guest@example.com');
        $this->assertNotNull($guest->fresh()->email_verified_at);
        $this->assertTrue($guest->fresh()->hasRole('admin'));
        $this->send($visitor, 'GET', '/auth/v1/user')->assertOk()->assertJsonPath('user.email', 'guest@example.com');
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $guest->id, 'event' => 'invite_accepted']);

        // Spent: the same link opens nothing any more, and the address
        // cannot be invited again.
        $thief = ['jar' => []];
        $this->send($thief, 'POST', '/auth/v1/verify', ['type' => 'invite', 'token' => $second, 'email' => 'guest@example.com', 'password' => 'An0ther-Passw0rd!!'])
            ->assertStatus(401)
            ->assertJsonPath('code', 'invalid_token');
        $this->send($thief, 'GET', '/auth/v1/user')->assertStatus(401);
        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => 'guest@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'already_registered');

        // The password of the guest is the one chosen with the first use.
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => 'guest@example.com', 'password' => 'Ch0sen-By-The-Guest!'])->assertOk();
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => 'guest@example.com', 'password' => 'An0ther-Passw0rd!!'])->assertStatus(400);
    }

    public function test_an_invitation_expires_and_an_existing_account_cannot_be_invited(): void
    {
        $admin = $this->browserLogin($this->makeUser('admin'));
        $member = $this->makeUser();

        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => $member->email])
            ->assertStatus(422)
            ->assertJsonPath('code', 'already_registered');
        Notification::assertNothingSentTo($member);

        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => 'late@example.com'])->assertCreated();
        $guest = User::query()->where('email', 'late@example.com')->sole();
        $token = $this->invitationToken($guest);

        // An invited account cannot sign in before accepting.
        $this->send($admin, 'POST', '/auth/v1/logout')->assertOk();
        $this->travel((int) config('supabase-auth.invite.ttl_minutes') + 1)->minutes();

        $visitor = ['jar' => []];
        $this->send($visitor, 'POST', '/auth/v1/verify', ['type' => 'invite', 'token' => $token, 'email' => 'late@example.com'])
            ->assertStatus(401)
            ->assertJsonPath('code', 'invalid_token');
        $this->assertNull($guest->fresh()->email_verified_at);
    }

    public function test_an_invitation_ignores_the_case_of_the_address(): void
    {
        $admin = $this->browserLogin($this->makeUser('admin'));
        $member = $this->makeUser();
        $member->forceFill(['email' => 'taken@example.com'])->save();

        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => 'Taken@Example.com', 'role' => 'admin'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'already_registered');
        $this->assertSame(1, User::query()->whereRaw('lower(email) = ?', ['taken@example.com'])->count());
        $this->assertFalse($member->fresh()->hasRole('admin'));

        // A new address is stored in lower case, and inviting it again in
        // another case replaces the pending link instead of a second account.
        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => ' Mixed.Case@Example.com '])
            ->assertCreated()
            ->assertJsonPath('user.email', 'mixed.case@example.com');
        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => 'MIXED.CASE@EXAMPLE.COM'])
            ->assertOk()
            ->assertJsonPath('reinvited', true);
        $this->assertSame(1, User::query()->whereRaw('lower(email) = ?', ['mixed.case@example.com'])->count());
    }

    public function test_an_invitation_link_dies_when_the_account_is_confirmed_another_way(): void
    {
        $admin = $this->browserLogin($this->makeUser('admin'));
        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => 'stale@example.com'])->assertCreated();
        $guest = User::query()->where('email', 'stale@example.com')->sole();
        $token = $this->invitationToken($guest);

        // Confirmed by another flow (e-mail verification, password reset...)
        // with a password the person chose.
        $guest->forceFill(['email_verified_at' => now(), 'password' => Hash::make(self::PASSWORD)])->save();

        $visitor = ['jar' => []];
        $this->send($visitor, 'POST', '/auth/v1/verify', ['type' => 'invite', 'token' => $token, 'email' => 'stale@example.com', 'password' => 'Stolen-By-The-Link-1!'])
            ->assertStatus(401)
            ->assertJsonPath('code', 'invalid_token');
        $this->send($visitor, 'GET', '/auth/v1/user')->assertStatus(401);
        $this->assertDatabaseMissing('auth_one_time_tokens', ['user_id' => $guest->id, 'type' => 'invite']);

        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => 'stale@example.com', 'password' => self::PASSWORD])->assertOk();
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => 'stale@example.com', 'password' => 'Stolen-By-The-Link-1!'])->assertStatus(400);

        // The service itself never overwrites the password of a verified account.
        app(InvitationService::class)->accept($guest->fresh(), 'Stolen-By-The-Link-1!');
        $this->assertTrue(Hash::check(self::PASSWORD, $guest->fresh()->password));

        // The Verified event of the framework forgets the pending links too.
        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => 'event@example.com'])->assertCreated();
        $other = User::query()->where('email', 'event@example.com')->sole();
        $other->forceFill(['email_verified_at' => now()])->save();
        event(new Verified($other));
        $this->assertDatabaseMissing('auth_one_time_tokens', ['user_id' => $other->id, 'type' => 'invite']);
    }

    public function test_a_banned_invited_account_keeps_its_link_for_after_the_ban(): void
    {
        $admin = $this->browserLogin($this->makeUser('admin'));
        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => 'paused@example.com'])->assertCreated();
        $guest = User::query()->where('email', 'paused@example.com')->sole();
        $token = $this->invitationToken($guest);
        $this->send($admin, 'POST', "/auth/v1/admin/users/{$guest->id}/ban", ['duration' => '1h'])->assertOk();

        $visitor = ['jar' => []];
        $body = ['type' => 'invite', 'token' => $token, 'email' => 'paused@example.com', 'password' => 'Ch0sen-By-The-Guest!'];
        $this->send($visitor, 'POST', '/auth/v1/verify', $body)->assertStatus(403)->assertJsonPath('code', 'user_banned');
        $this->assertNull($guest->fresh()->email_verified_at);

        $this->travel(61)->minutes();
        $this->send($visitor, 'POST', '/auth/v1/verify', $body)->assertOk();
        $this->send($visitor, 'POST', '/auth/v1/verify', $body)->assertStatus(401);
    }

    public function test_malformed_identifiers_are_not_found(): void
    {
        $admin = $this->browserLogin($this->makeUser('admin'));
        $target = $this->makeUser();

        $this->send($admin, 'POST', '/auth/v1/admin/users/abc/ban', ['duration' => '1h'])->assertStatus(404);
        $this->send($admin, 'POST', '/auth/v1/admin/users/abc/unban')->assertStatus(404);
        $this->send($admin, 'GET', '/auth/v1/admin/users/abc/sessions')->assertStatus(404);
        $this->send($admin, 'DELETE', '/auth/v1/admin/users/abc/sessions')->assertStatus(404);
        $this->send($admin, 'DELETE', '/auth/v1/admin/users/abc/factors')->assertStatus(404);
        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$target->id}/sessions/not-a-uuid")->assertStatus(404);
    }

    public function test_an_administrator_lists_and_revokes_the_sessions_of_a_user(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        $browser = $this->browserLogin($user);
        $login = $this->tokenLogin($user, 'phone');
        $api = $this->tokenDevice($login['token']);
        $otherBrowser = $this->browserLogin($other);

        $adminUser = $this->makeUser('admin');
        $admin = $this->browserLogin($adminUser);

        $sessions = $this->send($admin, 'GET', "/auth/v1/admin/users/{$user->id}/sessions")->assertOk()->json('sessions');
        $this->assertCount(2, $sessions);
        $this->assertEqualsCanonicalizing(['browser', 'token'], array_column($sessions, 'kind'));
        $this->assertArrayHasKey('ip', $sessions[0]);
        $this->assertArrayHasKey('user_agent', $sessions[0]);
        $this->assertArrayHasKey('last_seen_at', $sessions[0]);
        $this->send($admin, 'GET', '/auth/v1/admin/users/999999/sessions')->assertStatus(404);

        $browserSession = collect($sessions)->firstWhere('kind', 'browser')['id'];
        $otherSession = AuthSession::query()->where('user_id', $other->id)->sole()->id;

        // A session is only reachable through its own user.
        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$user->id}/sessions/{$otherSession}")->assertStatus(404);
        $this->send($otherBrowser, 'GET', '/auth/v1/user')->assertOk();

        // One device: its cookie is dead, the token client is untouched.
        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$user->id}/sessions/{$browserSession}")->assertOk()->assertJsonPath('id', $browserSession);
        $this->send($browser, 'GET', '/auth/v1/user')->assertStatus(401);
        $this->send($api, 'GET', '/auth/v1/user')->assertOk();
        $this->assertDatabaseHas('auth_audit_log', ['session_id' => $browserSession, 'event' => 'session_revoked']);

        // Every device: the access token and its refresh token are dead too.
        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$user->id}/sessions")->assertOk()->assertJsonPath('revoked', 1);
        $this->send($api, 'GET', '/auth/v1/user')->assertStatus(401);
        $this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])->assertStatus(400);
        $this->assertSame([], $this->send($admin, 'GET', "/auth/v1/admin/users/{$user->id}/sessions")->assertOk()->json('sessions'));

        // The administrator and the other user keep their own session.
        $this->send($otherBrowser, 'GET', '/auth/v1/user')->assertOk();
        $this->assertSame(2, Activity::query()->where('event', 'sessions_revoked')->where('subject_id', $user->id)->where('causer_id', $adminUser->id)->count());

        // The user signs in again normally.
        $this->browserLogin($user);
    }

    public function test_the_mfa_reset_of_an_administrator_is_written_to_the_activity_log(): void
    {
        $user = $this->makeUser();
        $adminUser = $this->makeUser('admin');
        $admin = $this->browserLogin($adminUser);

        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$user->id}/factors")->assertOk();

        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'mfa_reset']);
        $this->assertSame(1, Activity::query()->where('event', 'mfa_reset')->where('subject_id', $user->id)->where('causer_id', $adminUser->id)->count());
    }

    public function test_a_banned_account_is_refused_until_the_ban_expires(): void
    {
        $this->freezeSecond();

        $user = $this->makeUser();
        $browser = $this->browserLogin($user);
        $login = $this->tokenLogin($user);
        $api = $this->tokenDevice($login['token']);
        $personal = $this->tokenDevice($user->createToken('script')->plainTextToken);
        $this->send($personal, 'GET', '/auth/v1/user')->assertOk();

        $adminUser = $this->makeUser('admin');
        $admin = $this->browserLogin($adminUser);

        $this->send($admin, 'POST', "/auth/v1/admin/users/{$user->id}/ban", [])->assertStatus(422);
        $this->send($admin, 'POST', "/auth/v1/admin/users/{$user->id}/ban", ['duration' => 'forever'])->assertStatus(422);
        $this->send($admin, 'POST', "/auth/v1/admin/users/{$user->id}/ban", ['duration' => '0h'])->assertStatus(422);
        $this->send($admin, 'POST', "/auth/v1/admin/users/{$user->id}/ban", ['duration' => '900d'])->assertStatus(422);
        $this->send($admin, 'POST', "/auth/v1/admin/users/{$adminUser->id}/ban", ['duration' => '1h'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'self_ban');
        $this->send($admin, 'POST', '/auth/v1/admin/users/999999/ban', ['duration' => '1h'])->assertStatus(404);
        $this->assertNull($user->fresh()->banned_until);

        $until = now()->addHour();
        $this->send($admin, 'POST', "/auth/v1/admin/users/{$user->id}/ban", ['duration' => '1h'])
            ->assertOk()
            ->assertJsonPath('banned_until', $until->toIso8601String());

        $user->refresh();
        $this->assertTrue($user->banned_until->equalTo($until));
        $this->assertFalse($user->is_blocked, 'the permanent block is another switch');
        $this->assertFalse(AccountState::isActive($user), 'realtime authorisations are refused too');
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'user_banned']);
        $this->assertSame(1, Activity::query()->where('event', 'banned')->where('subject_id', $user->id)->where('causer_id', $adminUser->id)->count());

        // Everything the account held is closed: device sessions, Sanctum
        // tokens (HandleBlockStatusChange::closeAccess).
        $this->assertSame(0, AuthSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->count());
        $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', $user->id)->count());
        $this->send($browser, 'GET', '/auth/v1/user')->assertStatus(403)->assertJsonPath('code', 'user_banned');
        $this->send($browser, 'GET', '/auth/v1/user')->assertStatus(401);
        $this->send($api, 'GET', '/auth/v1/user')->assertStatus(401);
        $this->send($personal, 'GET', '/auth/v1/user')->assertStatus(401);

        // Refused with its own error at every door: refresh, both logins.
        $this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])
            ->assertStatus(403)
            ->assertJsonPath('code', 'user_banned')
            ->assertJsonPath('banned_until', $until->toIso8601String());
        $this->assertLoginRefusedAsBanned($user, $until->toIso8601String());

        // One second before the end: still banned.
        $this->travelTo($until->copy()->subSecond());
        $this->assertLoginRefusedAsBanned($user, $until->toIso8601String());

        // The date is past: nothing ran, the account signs in again.
        $this->travelTo($until->copy()->addSecond());
        $this->assertTrue(AccountState::isActive($user->fresh()));
        $again = $this->browserLogin($user);
        $this->send($again, 'GET', '/auth/v1/user')->assertOk();
        $this->tokenLogin($user);
    }

    public function test_a_session_opened_before_the_ban_cannot_outlive_it_and_unban_reopens_the_account(): void
    {
        $user = $this->makeUser();
        $adminUser = $this->makeUser('admin');
        $admin = $this->browserLogin($adminUser);

        $this->send($admin, 'POST', "/auth/v1/admin/users/{$user->id}/ban", ['duration' => '7d'])->assertOk();

        // A credential the ban did not see (personal token minted by a
        // trusted path during the ban): refused by the session middleware.
        $personal = $this->tokenDevice($user->createToken('late')->plainTextToken);
        $this->send($personal, 'GET', '/auth/v1/user')
            ->assertStatus(403)
            ->assertJsonPath('code', 'user_banned');
        $this->send($personal, 'GET', '/api/user-menus')->assertStatus(403)->assertJsonPath('code', 'user_banned');

        $this->send($admin, 'POST', "/auth/v1/admin/users/{$user->id}/unban")
            ->assertOk()
            ->assertJsonPath('banned_until', null);
        $this->assertNull($user->fresh()->banned_until);
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'user_unbanned']);
        $this->assertSame(1, Activity::query()->where('event', 'unbanned')->where('subject_id', $user->id)->count());

        $this->send($personal, 'GET', '/auth/v1/user')->assertOk();
        $this->browserLogin($user);

        // Unbanning an account that is not banned is a no-op.
        $this->send($admin, 'POST', "/auth/v1/admin/users/{$user->id}/unban")->assertOk();
        $this->assertSame(1, Activity::query()->where('event', 'unbanned')->where('subject_id', $user->id)->count());
    }

    public function test_the_users_listing_reports_the_invitation_and_the_ban(): void
    {
        $adminUser = $this->makeUser('admin');
        $admin = $this->browserLogin($adminUser);
        $member = $this->makeUser();

        $this->send($admin, 'POST', '/auth/v1/admin/invite', ['email' => 'pending@example.com'])->assertCreated();
        $this->send($admin, 'POST', "/auth/v1/admin/users/{$member->id}/ban", ['duration' => '24h'])->assertOk();

        $rows = collect($this->send($admin, 'GET', '/api/users')->assertOk()->json('data'))->keyBy('email');

        $this->assertSame('invited', $rows['pending@example.com']['invitation_status']);
        $this->assertNull($rows[$member->email]['invitation_status']);
        $this->assertSame($member->fresh()->banned_until->toIso8601String(), $rows[$member->email]['banned_until']);
        $this->assertNull($rows[$adminUser->email]['banned_until']);
    }

    public function test_ban_durations_follow_the_supabase_format(): void
    {
        $this->assertSame(30, BanDuration::toMinutes('30m'));
        $this->assertSame(60, BanDuration::toMinutes('1h'));
        $this->assertSame(1440, BanDuration::toMinutes('24h'));
        $this->assertSame(10080, BanDuration::toMinutes('7d'));
        $this->assertSame(90, BanDuration::toMinutes('90'));
        $this->assertNull(BanDuration::toMinutes('none'));
        $this->assertFalse(BanDuration::isValid('1y'));
        $this->assertFalse(BanDuration::isValid('-5m'));
    }

    private function assertLoginRefusedAsBanned(User $user, string $until): void
    {
        $visitor = ['jar' => []];
        $this->send($visitor, 'POST', '/api/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(403)
            ->assertJsonPath('code', 'user_banned')
            ->assertJsonPath('banned_until', $until);
        $this->send($visitor, 'GET', '/auth/v1/user')->assertStatus(401);

        // A wrong password learns nothing about the ban.
        $this->send($visitor, 'POST', '/api/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertStatus(400)
            ->assertJsonMissingPath('code');

        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(403)
            ->assertJsonPath('code', 'user_banned')
            ->assertJsonPath('banned_until', $until);
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertStatus(400);
    }

    /**
     * Token of the last invitation e-mailed to the user.
     */
    private function invitationToken(User $user): string
    {
        $url = null;
        Notification::assertSentTo($user, InvitationNotification::class, function (InvitationNotification $notification) use (&$url): bool {
            $url = $notification->url;

            return true;
        });

        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);
        $this->assertSame('invite', $query['type']);
        $this->assertSame($user->email, $query['email']);

        return (string) $query['token'];
    }
}
