<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Http\Middleware\ApplyImpersonation;
use App\Models\Impersonation;
use App\Models\User;
use App\Notifications\ImpersonationEndedNotification;
use App\Services\Impersonation\ImpersonationDenyList;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Auth\Http\Middleware\AuthenticateSession;
use SupabaseLaravel\Auth\Models\AuthSession;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Voir en tant que: an administrator views the application as an
 * account, from his own cookie session. Real browser logins (cookie jar), so
 * the whole stateful pipeline runs.
 */
class ImpersonationTest extends AuthTestCase
{
    /** @var array{jar: array<string, string>, otp_required?: bool, otp_id?: ?string} */
    private array $browser;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->makeUser('admin');
        $this->member = $this->makeUser('user');
        $this->browser = $this->browserLogin($this->admin);

        Route::middleware(['api', 'auth:sanctum', 'rls'])->get('/api/_who', fn () => response()->json([
            'uid' => DB::selectOne('select auth.uid() as uid')->uid,
            'user' => auth()->id(),
        ]));
        Route::middleware(['api', 'auth:sanctum'])->get('/api/_log', function () {
            activity('probe')->log('probe');

            return response()->json(['log' => (int) Activity::query()->where('log_name', 'probe')->latest('id')->value('id')]);
        });
    }

    /** @param array<string, mixed> $data */
    private function go(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->send($this->browser, $method, $uri, $data);
    }

    private function start(?User $target = null, array $extra = []): TestResponse
    {
        return $this->go('POST', '/api/studio/impersonation', [
            'user_id' => ($target ?? $this->member)->id,
            'reason' => 'Reproduire le ticket support 4521',
        ] + $extra);
    }

    public function test_an_administrator_starts_and_ends_a_session_as_a_user(): void
    {
        Notification::fake();

        $this->start(null, ['minutes' => 20])->assertCreated()->assertJsonPath('data.user.id', $this->member->id);

        $record = Impersonation::query()->sole();
        $this->assertSame($this->admin->id, $record->admin_id);
        $this->assertSame($this->member->id, $record->user_id);
        $this->assertNull($record->ended_at);
        $this->assertEqualsWithDelta(20, $record->started_at->diffInMinutes($record->expires_at), 1);

        $this->go('GET', '/api/authenticate')
            ->assertOk()
            ->assertJsonPath('user.id', $this->member->id)
            ->assertJsonPath('impersonation.active', true)
            ->assertJsonPath('impersonation.user.id', $this->member->id);

        $this->go('DELETE', '/api/studio/impersonation')->assertOk();

        $this->assertNotNull($record->fresh()->ended_at);
        $this->go('GET', '/api/authenticate')
            ->assertJsonPath('user.id', $this->admin->id)
            ->assertJsonPath('impersonation.active', false);
        $this->go('GET', '/api/studio/policies')->assertOk();
        Notification::assertSentTo($this->member, ImpersonationEndedNotification::class);
    }

    public function test_the_default_is_fifteen_minutes_and_the_maximum_is_sixty(): void
    {
        $this->start()->assertCreated();
        $this->assertEqualsWithDelta(15, Impersonation::query()->sole()->started_at->diffInMinutes(Impersonation::query()->sole()->expires_at), 1);
        $this->go('DELETE', '/api/studio/impersonation')->assertOk();

        $this->start(null, ['minutes' => 61])->assertUnprocessable()->assertJsonValidationErrors('minutes');
    }

    public function test_the_reason_is_required_and_bounded(): void
    {
        foreach ([null, 'trop bref', str_repeat('x', 501)] as $reason) {
            $this->go('POST', '/api/studio/impersonation', ['user_id' => $this->member->id, 'reason' => $reason])
                ->assertUnprocessable()->assertJsonValidationErrors('reason');
        }
        $this->assertSame(0, Impersonation::query()->count());
    }

    public function test_an_administrator_a_blocked_account_and_oneself_cannot_be_impersonated(): void
    {
        $this->start($this->makeUser('admin'))->assertForbidden()->assertJsonPath('impersonation_admin_target', true);
        $this->start($this->admin)->assertUnprocessable();

        $blocked = $this->makeUser('user');
        $blocked->blockUser();
        $this->start($blocked)->assertForbidden()->assertJsonPath('impersonation_blocked_target', true);

        $this->assertSame(0, Impersonation::query()->count());
    }

    public function test_sessions_cannot_be_nested(): void
    {
        $this->start()->assertCreated();

        $this->start($this->makeUser('user'))->assertStatus(409)->assertJsonPath('impersonation_nested', true);
        $this->assertSame(1, Impersonation::query()->count());
    }

    public function test_a_recent_authentication_is_required(): void
    {
        $session = AuthSession::query()->where('user_id', $this->admin->id)->sole();
        $session->forceFill(['reauthenticated_at' => now()->subHour(), 'created_at' => now()->subHour()])->save();

        $this->start()->assertForbidden()->assertJsonPath('reauthentication_required', true);
        $this->assertSame(0, Impersonation::query()->count());
    }

    public function test_only_an_administrator_starts_one(): void
    {
        $member = $this->browserLogin($this->member);
        $other = $this->makeUser('user');

        $this->send($member, 'POST', '/api/studio/impersonation', ['user_id' => $other->id, 'reason' => 'Reproduire le ticket support'])->assertForbidden();
        $this->send($member, 'GET', '/api/studio/impersonation')->assertForbidden();
    }

    public function test_the_session_expires_server_side(): void
    {
        $this->start(null, ['minutes' => 5])->assertCreated();
        $this->go('GET', '/api/notifications')->assertOk();

        $this->travel(6)->minutes();

        $this->go('GET', '/api/notifications')->assertForbidden()->assertJsonPath('impersonation_expired', true);
        $this->assertSame('expired', Impersonation::query()->sole()->end_reason);
        $this->go('GET', '/api/authenticate')->assertJsonPath('user.id', $this->admin->id)->assertJsonPath('impersonation.active', false);
    }

    public function test_requests_run_as_the_user_for_rls_and_activity_logs_carry_the_administrator(): void
    {
        $this->start()->assertCreated();

        $response = $this->go('GET', '/api/_who')->assertOk();
        $this->assertSame($this->member->id, (int) $response->json('uid'));
        $this->assertSame($this->member->id, (int) $response->json('user'));

        $log = Activity::query()->findOrFail($this->go('GET', '/api/_log')->assertOk()->json('log'));
        $this->assertSame($this->admin->id, $log->properties->get('impersonated_by'));

        $this->go('DELETE', '/api/studio/impersonation')->assertOk();

        $response = $this->go('GET', '/api/_who')->assertOk();
        $this->assertSame($this->admin->id, (int) $response->json('uid'));
        $this->assertNull(Activity::query()->findOrFail($this->go('GET', '/api/_log')->json('log'))->properties->get('impersonated_by'));
    }

    public function test_the_start_and_the_end_are_in_the_activity_log(): void
    {
        $this->start()->assertCreated();
        $this->go('DELETE', '/api/studio/impersonation')->assertOk();

        $events = Activity::query()->whereIn('event', ['impersonation.started', 'impersonation.ended'])->orderBy('id')->get();
        $this->assertSame(['impersonation.started', 'impersonation.ended'], $events->pluck('event')->all());
        $this->assertSame([$this->admin->id, $this->admin->id], $events->pluck('causer_id')->all());
        $this->assertSame($this->member->id, $events->first()->subject_id);
        $this->assertSame('Reproduire le ticket support 4521', $events->first()->properties->get('reason'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function deniedRequests(): array
    {
        return [
            'studio read' => ['GET', '/api/studio/policies'],
            'studio write' => ['POST', '/api/studio/sql'],
            'payments refund' => ['POST', '/api/studio/payments/00000000-0000-0000-0000-000000000000/refund'],
            'payments creation' => ['POST', '/api/payments'],
            'accounting write' => ['POST', '/api/studio/accounting/entries'],
            'change profile or password' => ['PATCH', '/api/users/some-slug'],
            'delete account' => ['DELETE', '/api/users/some-slug'],
            'create account' => ['POST', '/api/users'],
            'toggle 2FA' => ['POST', '/api/toggle-otp'],
            'send otp' => ['POST', '/api/send-otp'],
            'passkeys' => ['POST', '/auth/v1/passkeys'],
            'factors' => ['POST', '/auth/v1/factors'],
            'recovery codes' => ['POST', '/auth/v1/recovery-codes'],
            'token grant' => ['POST', '/auth/v1/token'],
            'forgot password' => ['POST', '/api/forgot-password'],
            'admin area' => ['GET', '/api/admin/dashboard'],
            'login again' => ['POST', '/api/login'],
            'access token create' => ['POST', '/api/access-tokens'],
            'access token revoke' => ['DELETE', '/api/access-tokens/00000000-0000-4000-8000-000000000000'],
            'access token revoke by admin' => ['DELETE', '/api/users/some-slug/access-tokens/00000000-0000-4000-8000-000000000000'],
            'passkey enrolment' => ['POST', '/auth/v1/passkeys/options'],
            'mfa enrolment' => ['POST', '/auth/v1/factors/abc/verify'],
            'refresh token issuance' => ['POST', '/auth/v1/token?grant_type=refresh_token'],
            'sso exchange' => ['POST', '/auth/v1/sso/exchange'],
            'sso callback' => ['GET', '/auth/v1/sso/callback'],
            'external provider' => ['GET', '/auth/v1/authorize'],
        ];
    }

    #[DataProvider('deniedRequests')]
    public function test_sensitive_actions_are_refused_during_an_impersonation(string $method, string $uri): void
    {
        $this->start()->assertCreated();

        $this->go($method, $uri, [])->assertForbidden()->assertJsonPath('impersonation_forbidden', true);
    }

    public function test_the_deny_list_leaves_reads_and_the_end_of_the_session_alone(): void
    {
        $this->start()->assertCreated();

        $this->go('GET', '/api/notifications')->assertOk();
        $this->go('GET', '/api/user-menus')->assertOk();
        $this->go('POST', '/api/users/search', [])->assertStatus(403)->assertJsonMissingPath('impersonation_forbidden');
        $this->go('DELETE', '/api/studio/impersonation')->assertOk();
    }

    public function test_a_logout_ends_the_impersonation_and_signs_the_administrator_out(): void
    {
        $this->start()->assertCreated();
        $rememberToken = $this->member->fresh()->remember_token;

        $this->go('POST', '/api/logout')->assertOk();

        $this->assertNotNull(Impersonation::query()->sole()->ended_at);
        $this->assertSame($rememberToken, $this->member->fresh()->remember_token);
        $this->go('GET', '/api/authenticate')->assertJsonPath('status', false);
    }

    public function test_an_account_blocked_meanwhile_ends_the_session_without_signing_the_administrator_out(): void
    {
        $this->start()->assertCreated();
        $this->member->blockUser();

        $this->go('GET', '/api/authenticate')->assertOk()->assertJsonPath('user.id', $this->admin->id)->assertJsonPath('impersonation.active', false);
        $this->assertSame('target_unavailable', Impersonation::query()->sole()->end_reason);
    }

    public function test_the_administrator_session_survives_the_whole_impersonation(): void
    {
        $this->start()->assertCreated();
        foreach (range(1, 3) as $unused) {
            $this->go('GET', '/api/notifications')->assertOk();
        }
        $this->go('DELETE', '/api/studio/impersonation')->assertOk();

        $this->go('GET', '/api/authenticate')->assertJsonPath('user.id', $this->admin->id);
        $this->go('GET', '/api/studio/policies')->assertOk();
    }

    public function test_the_notification_can_be_turned_off(): void
    {
        Notification::fake();
        config(['impersonation.notify_user' => false]);

        $this->start()->assertCreated();
        $this->go('DELETE', '/api/studio/impersonation')->assertOk();

        Notification::assertNothingSent();
    }

    public function test_the_history_lists_the_sessions_of_an_account(): void
    {
        $this->start()->assertCreated();
        $this->go('DELETE', '/api/studio/impersonation')->assertOk();

        $this->go('GET', '/api/studio/impersonation?user_id='.$this->member->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.admin.id', $this->admin->id)
            ->assertJsonPath('data.0.reason', 'Reproduire le ticket support 4521');
    }

    public function test_the_middleware_follows_the_session_check_of_the_auth_package(): void
    {
        $api = array_values(app('router')->getMiddlewareGroups()['api']);

        $this->assertContains(ApplyImpersonation::class, $api);
        $this->assertGreaterThan(
            array_search(AuthenticateSession::class, $api, true),
            array_search(ApplyImpersonation::class, $api, true),
        );
    }

    public function test_the_deny_list_is_explicit(): void
    {
        $this->assertContains(['*', 'api/studio/*'], ImpersonationDenyList::DENIED);
    }
}
