<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Auth\Models\AuditLog;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Notifications\EmailChangeNotification;
use SupabaseLaravel\Auth\Notifications\InvitationNotification;
use SupabaseLaravel\Auth\Services\InvitationService;
use SupabaseLaravel\Auth\Services\MfaService;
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
            ['GET', '/auth/v1/admin/users', []],
            ['POST', '/auth/v1/admin/users', ['email' => 'created@example.com']],
            ['GET', "/auth/v1/admin/users/{$target->id}", []],
            ['PUT', "/auth/v1/admin/users/{$target->id}", ['user_metadata' => ['plan' => 'pro']]],
            ['DELETE', "/auth/v1/admin/users/{$target->id}", []],
            ['POST', '/auth/v1/admin/generate_link', ['type' => 'magiclink', 'email' => $target->email]],
            ['GET', "/auth/v1/admin/users/{$target->id}/factors", []],
            ['DELETE', "/auth/v1/admin/users/{$target->id}/factors/00000000-0000-0000-0000-000000000000", []],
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
        $this->assertDatabaseMissing('users', ['email' => 'created@example.com']);
        $this->assertNull($target->fresh()->banned_until);
        $this->assertNull($target->fresh()->raw_user_meta_data);
        $this->assertDatabaseMissing('auth_one_time_tokens', ['user_id' => $target->id]);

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
        $this->send($visitor, 'GET', '/auth/v1/user')->assertOk()->assertJsonPath('email', 'guest@example.com');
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
        $this->send($admin, 'GET', '/auth/v1/admin/users/abc')->assertStatus(404);
        $this->send($admin, 'PUT', '/auth/v1/admin/users/abc', ['user_metadata' => ['a' => 1]])->assertStatus(404);
        $this->send($admin, 'DELETE', '/auth/v1/admin/users/abc')->assertStatus(404);
        $this->send($admin, 'GET', '/auth/v1/admin/users/abc/factors')->assertStatus(404);
        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$target->id}/factors/not-a-uuid")->assertStatus(404);
        $this->assertNotNull($target->fresh());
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

    public function test_the_users_are_listed_by_page_with_the_gotrue_headers(): void
    {
        $admin = $this->browserLogin($this->makeUser('admin'));
        $members = [$this->makeUser(), $this->makeUser(), $this->makeUser(), $this->makeUser()];
        app(MfaService::class)->enrollEmail($members[0]);
        $total = User::query()->count();
        $last = (int) ceil($total / 2);

        $response = $this->send($admin, 'GET', '/auth/v1/admin/users?page=1&per_page=2')->assertOk();

        $this->assertSame('authenticated', $response->json('aud'));
        $this->assertCount(2, $response->json('users'));
        $this->assertSame((string) $total, $response->headers->get('X-Total-Count'));
        $link = (string) $response->headers->get('Link');
        $this->assertStringContainsString('/auth/v1/admin/users?page=2&per_page=2>; rel="next"', $link);
        $this->assertStringContainsString("/auth/v1/admin/users?page={$last}&per_page=2>; rel=\"last\"", $link);

        // The parser of supabase-js: the digit right after the first `=`.
        foreach (explode(',', $link) as $part) {
            $this->assertMatchesRegularExpression('/^\s*<[^=;,]+\?page=\d+&per_page=\d+>; rel="(next|last)"$/', $part);
        }

        // Ordered by id, the GoTrue user object with its factors.
        $ids = User::query()->orderBy('id')->limit(2)->pluck('id')->all();
        $this->assertSame($ids, array_column($response->json('users'), 'id'));
        $first = $response->json('users.0');
        foreach (['id', 'aud', 'role', 'email', 'email_confirmed_at', 'phone', 'app_metadata', 'user_metadata', 'identities', 'factors', 'created_at', 'updated_at'] as $key) {
            $this->assertArrayHasKey($key, $first);
        }

        $lastPage = $this->send($admin, 'GET', "/auth/v1/admin/users?page={$last}&per_page=2")->assertOk();
        $this->assertStringNotContainsString('rel="next"', (string) $lastPage->headers->get('Link'));
        $this->assertStringContainsString('rel="last"', (string) $lastPage->headers->get('Link'));

        $withFactor = collect($this->send($admin, 'GET', '/auth/v1/admin/users?per_page=50')->assertOk()->json('users'))->firstWhere('id', $members[0]->id);
        $this->assertSame('email', $withFactor['factors'][0]['factor_type']);

        $filtered = $this->send($admin, 'GET', '/auth/v1/admin/users?filter='.urlencode(strtoupper($members[1]->email)))->assertOk();
        $this->assertSame([$members[1]->id], array_column($filtered->json('users'), 'id'));
        $this->assertSame('1', $filtered->headers->get('X-Total-Count'));

        $this->send($admin, 'GET', '/auth/v1/admin/users?per_page=100000')->assertStatus(422);
        $this->send($admin, 'GET', '/auth/v1/admin/users?page=0')->assertStatus(422);
    }

    public function test_an_administrator_creates_a_user_within_the_roles_already_allowed(): void
    {
        $adminUser = $this->makeUser('admin');
        $admin = $this->browserLogin($adminUser);

        $response = $this->send($admin, 'POST', '/auth/v1/admin/users', [
            'email' => ' New.Member@Example.com ',
            'password' => 'Ch0sen-By-The-Admin!',
            'email_confirm' => true,
            'user_metadata' => ['first_name' => 'Ada', 'plan' => 'pro'],
            'app_metadata' => ['plan' => 'gold', 'roles' => ['admin'], 'provider' => 'forged'],
            'role' => 'authenticated',
        ])->assertOk();

        $created = User::query()->where('email', 'new.member@example.com')->sole();
        $response->assertJsonPath('id', $created->id)
            ->assertJsonPath('email', 'new.member@example.com')
            ->assertJsonPath('role', 'authenticated')
            ->assertJsonPath('user_metadata.plan', 'pro')
            ->assertJsonPath('app_metadata.plan', 'gold')
            ->assertJsonPath('app_metadata.provider', 'email')
            ->assertJsonPath('app_metadata.roles', ['user'])
            ->assertJsonPath('factors', []);
        $this->assertNotNull($response->json('email_confirmed_at'));
        $this->assertSame('Ada', $created->first_name);
        $this->assertTrue($created->hasRole('user'));
        $this->assertFalse($created->hasRole('admin'));
        $this->assertArrayNotHasKey('roles', $created->raw_app_meta_data);
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $created->id, 'event' => 'admin_user_created']);
        Notification::assertNothingSentTo($created);

        // The password works at once.
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => 'new.member@example.com', 'password' => 'Ch0sen-By-The-Admin!'])->assertOk();

        // Unconfirmed by default, a role of the invitations, a ban, a number.
        $other = $this->send($admin, 'POST', '/auth/v1/admin/users', [
            'email' => 'second@example.com',
            'role' => 'admin',
            'ban_duration' => '1h',
            'phone' => '+33 6 12 34 56 78',
            'phone_confirm' => true,
        ])->assertOk();
        $this->assertNull($other->json('email_confirmed_at'));
        $this->assertSame('+33612345678', $other->json('phone'));
        $this->assertNotNull($other->json('phone_confirmed_at'));
        $this->assertNotNull($other->json('banned_until'));
        $this->assertTrue(User::query()->where('email', 'second@example.com')->sole()->hasRole('admin'));

        // Refused: an address taken (whatever its case), no address, a role
        // nobody may give, a bad number, a verified number already taken.
        $this->send($admin, 'POST', '/auth/v1/admin/users', ['email' => 'NEW.member@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'email_exists');
        $this->send($admin, 'POST', '/auth/v1/admin/users', ['phone' => '+33612345679'])->assertStatus(422);
        $this->send($admin, 'POST', '/auth/v1/admin/users', ['email' => 'root@example.com', 'role' => 'service_role'])->assertStatus(422);
        $this->send($admin, 'POST', '/auth/v1/admin/users', ['email' => 'root@example.com', 'role' => 'super-admin'])->assertStatus(422);
        $this->send($admin, 'POST', '/auth/v1/admin/users', ['email' => 'root@example.com', 'phone' => '0612'])->assertStatus(422)->assertJsonPath('code', 'invalid_phone');
        $this->send($admin, 'POST', '/auth/v1/admin/users', ['email' => 'root@example.com', 'phone' => '+33612345678', 'phone_confirm' => true])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'phone_exists');
        $this->send($admin, 'POST', '/auth/v1/admin/users', ['email' => 'root@example.com', 'ban_duration' => '900d'])->assertStatus(422);
        $this->send($admin, 'POST', '/auth/v1/admin/users', ['email' => 'root@example.com', 'password' => 'short'])->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'root@example.com']);
    }

    public function test_an_administrator_reads_and_updates_a_user_as_gotrue(): void
    {
        $adminUser = $this->makeUser('admin');
        $admin = $this->browserLogin($adminUser);
        $user = $this->makeUser();
        $other = $this->makeUser();
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);

        $this->send($admin, 'GET', "/auth/v1/admin/users/{$user->id}")
            ->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('email', $user->email)
            ->assertJsonPath('aud', 'authenticated');
        $this->send($admin, 'GET', '/auth/v1/admin/users/999999')
            ->assertStatus(404)
            ->assertJsonPath('error_code', 'user_not_found');
        $this->send($admin, 'PUT', '/auth/v1/admin/users/999999', ['user_metadata' => ['a' => 1]])->assertStatus(404);

        // Metadata objects are merged; a null removes a key.
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", ['user_metadata' => ['plan' => 'pro', 'team' => 'a'], 'app_metadata' => ['tier' => 1, 'roles' => ['admin']]])->assertOk();
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", ['user_metadata' => ['team' => null], 'app_metadata' => ['zone' => 'eu']])
            ->assertOk()
            ->assertJsonPath('user_metadata', ['plan' => 'pro'])
            ->assertJsonPath('app_metadata.tier', 1)
            ->assertJsonPath('app_metadata.zone', 'eu')
            ->assertJsonPath('app_metadata.roles', ['user']);

        // A new address is set as given; a link sent to the former one dies.
        $hash = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'magiclink', 'email' => $user->email])->assertOk()->json('hashed_token');
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$other->id}", ['email' => strtoupper($user->email)])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'email_exists');
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", ['email' => 'Moved@Example.com'])->assertOk()->assertJsonPath('email', 'moved@example.com');
        $this->json('POST', '/auth/v1/verify', ['type' => 'magiclink', 'token_hash' => $hash])->assertStatus(401);

        // Confirmations, the number, the role (within the allowed ones).
        $user->forceFill(['email_verified_at' => null])->save();
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", ['email_confirm' => true, 'phone' => '+33698765432', 'phone_confirm' => true, 'role' => 'admin'])
            ->assertOk()
            ->assertJsonPath('phone', '+33698765432');
        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertNotNull($user->phone_verified_at);
        $this->assertTrue($user->hasRole('admin'));
        $this->assertFalse($user->hasRole('user'));
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$other->id}", ['phone' => '+33698765432', 'phone_confirm' => true])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'phone_exists');
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", ['role' => 'service_role'])->assertStatus(422);
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", ['role' => 'authenticated'])->assertOk();
        $this->assertTrue($user->fresh()->hasRole('admin'));

        // What opens the account of another administrator is never handed
        // over (the bound of the impersonation): password, address, number,
        // sign-in links. Their own account stays theirs to change.
        foreach ([['password' => 'Taken-Over-Pass-1!'], ['email' => 'taken@example.com'], ['phone' => '+33611111111']] as $body) {
            $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", $body)
                ->assertStatus(403)
                ->assertJsonPath('code', 'admin_target');
        }
        foreach (['magiclink', 'recovery'] as $type) {
            $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => $type, 'email' => 'moved@example.com'])->assertStatus(403);
        }
        $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'email_change_new', 'email' => 'moved@example.com', 'new_email' => 'taken@example.com'])->assertStatus(403);
        $this->assertDatabaseMissing('auth_one_time_tokens', ['user_id' => $user->id, 'used_at' => null]);
        $this->assertSame('moved@example.com', $user->fresh()->email);
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$adminUser->id}", ['user_metadata' => ['me' => true], 'phone' => '+33622222222'])->assertOk();
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", ['role' => 'user'])->assertOk();
        $this->assertFalse($user->fresh()->hasRole('admin'));

        // A new password cuts the sessions of the account.
        $this->send($device, 'GET', '/auth/v1/user')->assertOk();
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", ['password' => 'Reset-By-The-Admin-1!'])->assertOk();
        $this->send($device, 'GET', '/auth/v1/user')->assertStatus(401);
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => 'moved@example.com', 'password' => 'Reset-By-The-Admin-1!'])->assertOk();
        $this->send($admin, 'GET', '/auth/v1/user')->assertOk();

        // Ban and unban; never oneself.
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", ['ban_duration' => '24h'])->assertOk();
        $this->assertTrue($user->fresh()->banned_until->isFuture());
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", ['ban_duration' => 'forever'])->assertStatus(422);
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", ['ban_duration' => 'none'])->assertOk()->assertJsonMissingPath('banned_until');
        $this->assertNull($user->fresh()->banned_until);
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$adminUser->id}", ['ban_duration' => '1h'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'self_ban');
        $this->assertNull($adminUser->fresh()->banned_until);

        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'admin_user_updated']);
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'user_banned']);
    }

    public function test_an_administrator_deletes_a_user(): void
    {
        $adminUser = $this->makeUser('admin');
        $admin = $this->browserLogin($adminUser);
        $user = $this->makeUser();
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);
        app(MfaService::class)->enrollTotp($user);
        $invited = $this->makeUser();
        $invited->forceFill(['invited_by' => $user->id, 'invited_at' => now()])->save();

        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$adminUser->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'self_delete');

        $this->send($device, 'GET', '/auth/v1/user')->assertOk();

        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$user->id}", ['should_soft_delete' => false])
            ->assertOk()
            ->assertExactJson([]);

        $this->assertNull(User::query()->find($user->id));
        $this->assertSame(0, AuthSession::query()->where('user_id', $user->id)->count());
        $this->assertSame(0, MfaFactor::query()->where('user_id', $user->id)->count());
        $this->assertNotNull($invited->fresh());
        $this->send($device, 'GET', '/auth/v1/user')->assertStatus(401);
        $this->send($admin, 'GET', "/auth/v1/admin/users/{$user->id}")->assertStatus(404);
        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$user->id}")->assertStatus(404);

        $entry = AuditLog::query()->where('event', 'admin_user_deleted')->sole();
        $this->assertSame($user->id, $entry->payload['user_id']);
        $this->assertSame($adminUser->id, $entry->payload['by']);
        $this->assertFalse($entry->payload['soft']);
    }

    public function test_a_soft_deleted_user_keeps_its_row_but_never_signs_in_again(): void
    {
        $adminUser = $this->makeUser('admin');
        $admin = $this->browserLogin($adminUser);
        $user = $this->makeUser();
        $user->forceFill(['phone' => '+33612345678', 'phone_verified_at' => now(), 'raw_user_meta_data' => json_encode(['plan' => 'pro'])])->save();
        $email = $user->email;
        $login = $this->tokenLogin($user);
        $device = $this->tokenDevice($login['token']);
        app(MfaService::class)->enrollTotp($user);
        $user->createToken('cli');
        $provider = (string) Str::uuid();
        DB::table('auth_sso_providers')->insert(['id' => $provider, 'type' => 'oidc', 'name' => 'Corp', 'domains' => '[]', 'config' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('auth_identities')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'provider_id' => $provider, 'subject' => 'sub-1', 'created_at' => now(), 'updated_at' => now()]);
        $link = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'magiclink', 'email' => $email])->assertOk()->json('hashed_token');

        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$user->id}", ['should_soft_delete' => true])
            ->assertOk()
            ->assertExactJson([]);

        // The row stays, anonymised and closed.
        $row = User::query()->find($user->id);
        $this->assertNotNull($row);
        $this->assertNotNull($row->getAttribute('deleted_at'));
        $this->assertNotSame($email, $row->email);
        $this->assertStringEndsWith('@deleted.invalid', $row->email);
        $this->assertStringNotContainsString(Str::before($email, '@'), $row->email);
        $this->assertNotSame('+33612345678', $row->phone);
        $this->assertNull($row->phone_verified_at);
        $this->assertNull($row->raw_user_meta_data);
        $this->assertFalse(Hash::check(self::PASSWORD, (string) $row->password));
        $this->assertTrue($row->banned_until->isFuture());
        $this->assertSame(0, AuthSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->count());
        $this->assertSame(0, MfaFactor::query()->where('user_id', $user->id)->count());
        $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', $user->id)->count());
        $this->assertDatabaseMissing('auth_identities', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('auth_one_time_tokens', ['user_id' => $user->id]);

        $entry = AuditLog::query()->where('event', 'admin_user_deleted')->sole();
        $this->assertSame($adminUser->id, $entry->payload['by']);
        $this->assertTrue($entry->payload['soft']);

        // No grant opens it again: password, refresh token, magic link, access token.
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $email, 'password' => self::PASSWORD])->assertStatus(400);
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $row->email, 'password' => self::PASSWORD])->assertStatus(400);
        $this->assertContains($this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])->getStatusCode(), [400, 403]);
        $this->json('POST', '/auth/v1/verify', ['type' => 'magiclink', 'token_hash' => $link])->assertStatus(401);
        $this->assertContains($this->send($device, 'GET', '/auth/v1/user')->getStatusCode(), [401, 403]);

        // Out of the administration: not listed, not found, the ban cannot be lifted.
        $this->assertNotContains($user->id, array_column($this->send($admin, 'GET', '/auth/v1/admin/users')->assertOk()->json('users'), 'id'));
        $this->send($admin, 'GET', "/auth/v1/admin/users/{$user->id}")->assertStatus(404);
        $this->send($admin, 'PUT', "/auth/v1/admin/users/{$user->id}", ['ban_duration' => 'none'])->assertStatus(404);
        $this->send($admin, 'POST', "/auth/v1/admin/users/{$user->id}/unban")->assertStatus(404);
        $this->send($admin, 'GET', "/auth/v1/admin/users/{$user->id}/sessions")->assertStatus(404);

        // The address is free again: an administrator, or a sign-up, reuses it.
        $this->send($admin, 'POST', '/auth/v1/admin/users', ['email' => $email, 'password' => 'Nw8$hT3!pQ6&zK1m', 'email_confirm' => true])
            ->assertOk()
            ->assertJsonPath('email', $email);
        $this->assertSame(2, User::query()->whereIn('id', [$user->id])->orWhere('email', $email)->count());
    }

    public function test_a_sign_up_reuses_the_address_of_a_soft_deleted_user(): void
    {
        $admin = $this->browserLogin($this->makeUser('admin'));
        $user = $this->makeUser();
        $email = $user->email;

        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$user->id}", ['should_soft_delete' => true])->assertOk();

        $this->json('POST', '/auth/v1/signup', ['email' => $email, 'password' => 'Nw8$hT3!pQ6&zK1m'])->assertOk();
        $fresh = User::query()->where('email', $email)->sole();
        $this->assertNotSame($user->id, $fresh->id);
        $this->assertNull($fresh->getAttribute('deleted_at'));
    }

    public function test_generated_links_are_answered_not_mailed_and_open_verify(): void
    {
        $adminUser = $this->makeUser('admin');
        $admin = $this->browserLogin($adminUser);
        $member = $this->makeUser();

        // Magic link: with `token_hash` alone, then with `token` and `email`.
        $link = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'magiclink', 'email' => strtoupper($member->email)])
            ->assertOk()
            ->assertJsonPath('id', $member->id)
            ->assertJsonPath('email', $member->email)
            ->assertJsonPath('verification_type', 'magiclink')
            ->assertJsonPath('redirect_to', config('supabase-auth.magic_link.redirect'));
        $this->assertSame($link->json('email_otp'), $link->json('hashed_token'));
        $this->assertStringStartsWith(url('/auth/v1/verify').'?', $link->json('action_link'));
        parse_str((string) parse_url($link->json('action_link'), PHP_URL_QUERY), $query);
        $this->assertSame(['token' => $link->json('hashed_token'), 'type' => 'magiclink', 'email' => $member->email, 'redirect_to' => config('supabase-auth.magic_link.redirect')], $query);
        $this->assertDatabaseMissing('auth_one_time_tokens', ['token_hash' => $link->json('hashed_token')]);

        $this->json('POST', '/auth/v1/verify', ['type' => 'magiclink', 'token_hash' => $link->json('hashed_token')])
            ->assertOk()
            ->assertJsonPath('user.id', $member->id);
        $this->json('POST', '/auth/v1/verify', ['type' => 'magiclink', 'token_hash' => $link->json('hashed_token')])->assertStatus(401);
        $otp = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'magiclink', 'email' => $member->email])->json('email_otp');
        $this->json('POST', '/auth/v1/verify', ['type' => 'magiclink', 'token' => $otp, 'email' => $member->email])->assertOk();

        // A redirect on the origin of the page is kept, any other is not.
        $kept = $this->send($admin, 'POST', '/auth/v1/admin/generate_link?redirect_to='.urlencode('http://localhost:4200/welcome'), ['type' => 'magiclink', 'email' => $member->email])->assertOk();
        $this->assertSame('http://localhost:4200/welcome', $kept->json('redirect_to'));
        $this->assertStringContainsString('redirect_to='.urlencode('http://localhost:4200/welcome'), $kept->json('action_link'));
        $dropped = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'magiclink', 'email' => $member->email, 'redirectTo' => 'https://evil.example/steal'])->assertOk();
        $this->assertSame(config('supabase-auth.magic_link.redirect'), $dropped->json('redirect_to'));
        $this->assertStringNotContainsString('evil', $dropped->json('action_link'));

        // Recovery: a session in which the password is set.
        $recovery = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'recovery', 'email' => $member->email])
            ->assertOk()
            ->assertJsonPath('verification_type', 'recovery');
        $this->assertNotEmpty(config('supabase-auth.generate_link.recovery_redirect'));
        $recovery->assertJsonPath('redirect_to', config('supabase-auth.generate_link.recovery_redirect'));
        $this->json('POST', '/auth/v1/verify', ['type' => 'magiclink', 'token_hash' => $recovery->json('hashed_token')])->assertStatus(401);
        $this->json('POST', '/auth/v1/verify', ['type' => 'recovery', 'token_hash' => $recovery->json('hashed_token')])
            ->assertOk()
            ->assertJsonPath('user.id', $member->id);
        $again = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'recovery', 'email' => $member->email])->json('email_otp');
        $this->json('POST', '/auth/v1/verify', ['type' => 'recovery', 'token' => $again, 'email' => $member->email])->assertOk();
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $member->id, 'event' => 'recovery_used']);

        // The action link itself, opened in a browser (GET /verify): spent
        // once, the session in the fragment of the recovery page.
        $opened = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'recovery', 'email' => $member->email])->json('action_link');
        $location = (string) $this->get($opened)->assertStatus(303)->headers->get('Location');
        $this->assertStringStartsWith(config('supabase-auth.generate_link.recovery_redirect').'#', $location);
        $this->assertStringContainsString('access_token=', $location);
        $this->assertStringContainsString('error_code=otp_expired', (string) $this->get($opened)->assertStatus(303)->headers->get('Location'));

        // Signup: the account is created unconfirmed, the link confirms it.
        $signup = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'signup', 'email' => 'fresh@example.com', 'password' => 'Fresh-Signup-Pass-1!', 'data' => ['plan' => 'trial']])
            ->assertOk()
            ->assertJsonPath('verification_type', 'signup')
            ->assertJsonPath('email_confirmed_at', null)
            ->assertJsonPath('user_metadata.plan', 'trial');
        $fresh = User::query()->where('email', 'fresh@example.com')->sole();
        $this->assertNull($fresh->email_verified_at);
        $this->assertTrue($fresh->hasRole('user'));
        $this->json('POST', '/auth/v1/verify', ['type' => 'signup', 'token_hash' => $signup->json('hashed_token')])->assertOk();
        $this->assertNotNull($fresh->fresh()->email_verified_at);
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => 'fresh@example.com', 'password' => 'Fresh-Signup-Pass-1!'])->assertOk();
        $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'signup', 'email' => 'fresh@example.com', 'password' => 'Fresh-Signup-Pass-1!'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'email_exists');
        $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'signup', 'email' => 'nopassword@example.com'])->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'nopassword@example.com']);

        // Invite: invited by the administrator, the invited person chooses a password.
        $invite = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'invite', 'email' => 'guest@example.com'])
            ->assertOk()
            ->assertJsonPath('verification_type', 'invite');
        $guest = User::query()->where('email', 'guest@example.com')->sole();
        $this->assertSame($adminUser->id, (int) $guest->invited_by);
        $invite->assertJsonPath('redirect_to', config('supabase-auth.invite.redirect'));
        $this->json('POST', '/auth/v1/verify', ['type' => 'invite', 'token_hash' => $invite->json('hashed_token'), 'password' => 'Ch0sen-By-The-Guest!'])->assertOk();
        $this->assertNotNull($guest->fresh()->email_verified_at);
        $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'invite', 'email' => 'guest@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'email_exists');

        // Change of address: the link confirms the new one.
        $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'email_change_new', 'email' => $member->email])->assertStatus(422);
        $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'email_change_new', 'email' => $member->email, 'new_email' => 'guest@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'email_exists');
        $change = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'email_change_new', 'email' => $member->email, 'new_email' => 'Changed@Example.com'])
            ->assertOk()
            ->assertJsonPath('verification_type', 'email_change');
        parse_str((string) parse_url($change->json('action_link'), PHP_URL_QUERY), $query);
        $this->assertSame('changed@example.com', $query['email']);
        $this->json('POST', '/auth/v1/verify', ['type' => 'email_change', 'token_hash' => $change->json('hashed_token')])->assertOk();
        $this->assertSame('changed@example.com', $member->fresh()->email);
        $current = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'email_change_current', 'email' => 'changed@example.com', 'new_email' => 'final@example.com'])->assertOk();
        $this->json('POST', '/auth/v1/verify', ['type' => 'email_change', 'token' => $current->json('email_otp'), 'email' => 'final@example.com'])->assertOk();
        $this->assertSame('final@example.com', $member->fresh()->email);
        $browser = $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'email_change_new', 'email' => 'final@example.com', 'new_email' => 'last@example.com'])->json('action_link');
        $this->assertStringContainsString('#message=', (string) $this->get($browser)->assertStatus(303)->headers->get('Location'));
        $this->assertSame('last@example.com', $member->fresh()->email);

        // Unknown accounts and types.
        $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'magiclink', 'email' => 'nobody@example.com'])
            ->assertStatus(404)
            ->assertJsonPath('error_code', 'user_not_found');
        $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'recovery', 'email' => 'nobody@example.com'])->assertStatus(404);
        $this->send($admin, 'POST', '/auth/v1/admin/generate_link', ['type' => 'sms', 'email' => $member->email])->assertStatus(422);

        // Nothing left by e-mail, and the audit names the type, never the token.
        Notification::assertNothingSentTo($member);
        Notification::assertNothingSentTo($fresh);
        Notification::assertNothingSentTo($guest);
        Notification::assertSentOnDemandTimes(EmailChangeNotification::class, 0);
        $entries = AuditLog::query()->where('event', 'admin_link_generated')->get();
        $this->assertGreaterThanOrEqual(8, $entries->count());
        $this->assertSame($adminUser->id, $entries->first()->payload['by']);
        $this->assertStringNotContainsString((string) $link->json('hashed_token'), json_encode($entries->pluck('payload')->all()));
    }

    public function test_an_administrator_lists_and_removes_one_factor_of_a_user(): void
    {
        $adminUser = $this->makeUser('admin');
        $admin = $this->browserLogin($adminUser);
        $user = $this->makeUser();
        $other = $this->makeUser();
        $mfa = app(MfaService::class);
        $email = $mfa->enrollEmail($user);
        $mfa->enrollTotp($user);
        $foreign = $mfa->enrollEmail($other);

        $factors = $this->send($admin, 'GET', "/auth/v1/admin/users/{$user->id}/factors")->assertOk()->json();
        $this->assertTrue(array_is_list($factors));
        $this->assertCount(2, $factors);
        $this->assertEqualsCanonicalizing(['email', 'totp'], array_column($factors, 'factor_type'));
        foreach (['id', 'friendly_name', 'factor_type', 'status', 'created_at', 'updated_at'] as $key) {
            $this->assertArrayHasKey($key, $factors[0]);
        }
        $this->send($admin, 'GET', '/auth/v1/admin/users/999999/factors')->assertStatus(404);

        // A factor is only reachable through its own user.
        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$user->id}/factors/{$foreign->id}")
            ->assertStatus(404)
            ->assertJsonPath('error_code', 'mfa_factor_not_found');
        $this->assertNotNull(MfaFactor::query()->find($foreign->id));

        $this->send($admin, 'DELETE', "/auth/v1/admin/users/{$user->id}/factors/{$email->id}")
            ->assertOk()
            ->assertJsonPath('id', $email->id)
            ->assertJsonPath('factor_type', 'email');
        $this->assertSame(['totp'], array_column($this->send($admin, 'GET', "/auth/v1/admin/users/{$user->id}/factors")->assertOk()->json(), 'factor_type'));

        $entry = AuditLog::query()->where('event', 'mfa_unenrolled')->where('user_id', $user->id)->sole();
        $this->assertSame($adminUser->id, $entry->payload['by']);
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
