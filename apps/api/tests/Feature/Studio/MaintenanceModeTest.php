<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Services\Studio\MaintenanceMode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Maintenance mode: every API request of a non-administrator answers 503
 * `{maintenance: true, message, until}` (Retry-After with an end time), the
 * administrators keep everything and can sign in, /api/settings tells everyone,
 * an announced start turns it on by itself.
 */
class MaintenanceModeTest extends AuthTestCase
{
    private const URL = '/api/studio/maintenance';

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function turnOn(array $state = []): void
    {
        app(MaintenanceMode::class)->update($state + ['enabled' => true]);
    }

    /**
     * A request from a visitor with nothing (no cookie, no token, no guard left over from a previous call).
     *
     * @param  array<string, string>  $headers
     */
    private function guest(string $method, string $uri, array $headers = []): TestResponse
    {
        $device = ['jar' => []];

        return $this->send($device, $method, $uri, [], $headers);
    }

    private function assertMaintenance(TestResponse $response): TestResponse
    {
        return $response->assertStatus(503)->assertJsonPath('maintenance', true)->assertJsonStructure(['maintenance', 'message', 'until']);
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function endpoints(): array
    {
        return [
            ['GET', '/api/user-menus'],
            ['GET', '/api/users'],
            ['POST', '/api/broadcasting/auth'],
            ['GET', '/rest/v1/menus'],
            ['POST', '/graphql/v1'],
            ['GET', '/storage/v1/bucket'],
            ['GET', '/sync/v1/pull'],
            ['POST', '/api/login'],
            ['POST', '/api/register'],
            ['GET', '/auth/v1/user'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_a_user_gets_503_everywhere_while_the_maintenance_is_on(string $method, string $uri): void
    {
        $user = $this->makeUser('user');
        $device = $this->tokenDevice($this->tokenLogin($user)['token']);
        $this->turnOn(['message' => 'Back soon']);

        if (str_starts_with($uri, '/graphql')) {
            // GraphQL wraps every error in its own envelope: status and message survive.
            $this->send($device, $method, $uri)->assertStatus(503)->assertJsonPath('errors.0.message', 'Back soon');
            $this->guest($method, $uri)->assertStatus(503);

            return;
        }

        $this->assertMaintenance($this->send($device, $method, $uri))->assertJsonPath('message', 'Back soon');
        $this->assertMaintenance($this->guest($method, $uri));
    }

    public function test_the_session_of_a_user_is_refused_too(): void
    {
        $device = $this->browserLogin($this->makeUser('user'));
        $this->turnOn();

        $this->assertMaintenance($this->send($device, 'GET', '/api/user-menus'));
        $this->assertMaintenance($this->send($device, 'GET', '/api/notifications'));
    }

    public function test_an_administrator_keeps_everything_with_a_session_or_a_token(): void
    {
        $admin = $this->makeUser('admin');
        $session = $this->browserLogin($admin);
        $token = $this->tokenDevice($this->tokenLogin($admin)['token']);
        $this->turnOn();

        $this->send($session, 'GET', '/api/user-menus')->assertOk();
        $this->send($session, 'GET', self::URL)->assertOk();
        $this->send($token, 'GET', '/api/user-menus')->assertOk();
        $this->assertNotSame(503, $this->send($token, 'GET', '/rest/v1/menus')->status());
        $this->assertNotSame(503, $this->send($token, 'GET', '/storage/v1/bucket')->status());
    }

    public function test_an_administrator_can_sign_in_while_the_maintenance_is_on(): void
    {
        $admin = $this->makeUser('admin');
        $this->turnOn();

        $device = $this->browserLogin($admin);

        $this->assertTrue($this->send($device, 'GET', '/api/authenticate')->assertOk()->json('status'));
        $this->send($device, 'GET', '/api/user-menus')->assertOk();
        $this->send($device, 'GET', '/api/settings')->assertOk();

        $this->get('/api/csrf-cookie')->assertNoContent();
        $this->assertNotSame(503, $this->json('GET', '/api/health')->status());
        $this->assertNotSame(503, $this->json('GET', '/auth/v1/captcha/challenge')->status());
    }

    public function test_a_second_factor_step_of_an_administrator_works_during_the_maintenance(): void
    {
        $admin = $this->makeUser('admin', otp: true);
        $this->turnOn();

        $device = $this->browserLogin($admin);
        $this->assertTrue($device['otp_required']);

        $this->verifyEmailOtp($device, $admin)->assertOk();
        $this->send($device, 'GET', '/api/user-menus')->assertOk();
    }

    public function test_a_user_cannot_sign_in_but_the_admin_login_answers_normally(): void
    {
        $user = $this->makeUser('user');
        $this->turnOn();

        $this->assertMaintenance($this->json('POST', '/api/login', ['email' => $user->email, 'password' => self::PASSWORD]));

        $answer = $this->json('POST', '/api/admin/login', ['email' => $user->email, 'password' => self::PASSWORD]);
        $this->assertNotSame(503, $answer->status(), 'the endpoint is reached; its own role check refuses the account');
        $this->assertNull($answer->json('maintenance'));
    }

    public function test_the_settings_tell_everyone_what_is_going_on(): void
    {
        $guest = ['jar' => []];

        $this->send($guest, 'GET', '/api/settings')->assertOk()->assertExactJson([
            ...$this->send($guest, 'GET', '/api/settings')->json(),
            'maintenance' => ['active' => false, 'message' => null, 'until' => null, 'scheduled_at' => null],
        ]);

        $until = now()->addHours(2)->startOfSecond();
        $this->turnOn(['messages' => ['fr' => 'Retour bientôt', 'en' => 'Back soon', 'pt' => 'Voltamos já'], 'until' => $until->toIso8601String()]);

        foreach (['fr' => 'Retour bientôt', 'en' => 'Back soon', 'pt' => 'Voltamos já'] as $locale => $text) {
            $maintenance = $this->send($guest, 'GET', '/api/settings', [], ['Accept-Language' => $locale])->assertOk()->json('maintenance');
            $this->assertTrue($maintenance['active']);
            $this->assertSame($text, $maintenance['message']);
            $this->assertTrue($until->equalTo($maintenance['until']));
            $this->assertNull($maintenance['scheduled_at']);
        }
    }

    public function test_the_503_carries_the_message_of_the_language_and_the_free_text_otherwise(): void
    {
        $this->turnOn(['message' => 'Free text', 'messages' => ['fr' => 'Texte français']]);

        $this->assertMaintenance($this->guest('GET', '/api/user-menus', ['Accept-Language' => 'fr-FR']))->assertJsonPath('message', 'Texte français');
        $this->assertMaintenance($this->guest('GET', '/api/user-menus', ['Accept-Language' => 'pt']))->assertJsonPath('message', 'Free text');

        $this->turnOn();
        $this->assertMaintenance($this->guest('GET', '/api/user-menus', ['Accept-Language' => 'en']))
            ->assertJsonPath('message', __('studio.maintenance_default', [], 'en'));
    }

    public function test_retry_after_is_sent_only_with_an_end_time(): void
    {
        $this->turnOn();
        $response = $this->assertMaintenance($this->guest('GET', '/api/user-menus'))->assertJsonPath('until', null);
        $this->assertFalse($response->headers->has('Retry-After'));

        $this->turnOn(['until' => now()->addMinutes(10)->toIso8601String()]);
        $response = $this->assertMaintenance($this->guest('GET', '/api/user-menus'));
        $retry = (int) $response->headers->get('Retry-After');
        $this->assertGreaterThan(590, $retry);
        $this->assertLessThanOrEqual(600, $retry);
        $this->assertNotNull($response->json('until'));
    }

    public function test_an_announced_start_turns_the_maintenance_on_by_itself_and_ends_at_the_end_time(): void
    {
        $start = now()->addHour()->startOfSecond();

        app(MaintenanceMode::class)->update([
            'enabled' => false,
            'message' => 'Planned',
            'scheduled_at' => $start->toIso8601String(),
            'until' => $start->copy()->addHour()->toIso8601String(),
        ]);

        $this->guest('GET', '/api/user-menus')->assertUnauthorized();
        $settings = $this->guest('GET', '/api/settings')->assertOk()->json('maintenance');
        $this->assertFalse($settings['active']);
        $this->assertSame('Planned', $settings['message']);
        $this->assertTrue($start->equalTo($settings['scheduled_at']));

        $this->travel(61)->minutes();
        $this->assertMaintenance($this->guest('GET', '/api/user-menus'));
        $this->assertTrue($this->guest('GET', '/api/settings')->json('maintenance.active'));

        $this->travel(61)->minutes();
        $this->guest('GET', '/api/user-menus')->assertUnauthorized();
        $this->assertSame(
            ['active' => false, 'message' => null, 'until' => null, 'scheduled_at' => null],
            $this->guest('GET', '/api/settings')->json('maintenance'),
        );
    }

    public function test_an_announced_start_without_an_end_stays_on_until_an_administrator_ends_it(): void
    {
        app(MaintenanceMode::class)->update(['enabled' => false, 'scheduled_at' => now()->addMinute()->toIso8601String()]);

        $this->travel(2)->days();
        $this->assertMaintenance($this->guest('GET', '/api/user-menus'));

        $admin = $this->makeUser('admin');
        $device = $this->browserLogin($admin);
        $this->send($device, 'PUT', self::URL, ['enabled' => false])->assertOk()->assertJsonPath('data.active', false)->assertJsonPath('data.scheduled_at', null);

        $this->send($device, 'GET', '/api/user-menus')->assertOk();
        $this->guest('GET', '/api/settings')->assertJsonPath('maintenance.active', false);
    }

    public function test_the_maintenance_is_off_by_default(): void
    {
        $this->assertFalse(app(MaintenanceMode::class)->active());
        $this->makeUser('user');
        $this->guest('GET', '/api/settings')->assertOk()->assertJsonPath('maintenance.active', false);
    }

    public function test_a_token_client_renews_its_session_during_the_maintenance(): void
    {
        $login = $this->tokenLogin($this->makeUser('admin'));
        $this->turnOn();

        $this->assertNotSame(503, $this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])->status());
        $this->assertMaintenance($this->json('POST', '/auth/v1/token?grant_type=password', ['email' => 'a@b.test', 'password' => 'x']));
    }

    public function test_artisan_commands_are_never_blocked(): void
    {
        $this->turnOn();

        $this->artisan('schedule:list')->assertSuccessful();
        $this->assertTrue(app(MaintenanceMode::class)->active());
    }

    public function test_only_an_administrator_reads_and_writes_the_state(): void
    {
        $this->assertSame(401, $this->json('GET', self::URL)->status());

        $device = $this->browserLogin($this->makeUser('user'));
        $this->send($device, 'GET', self::URL)->assertForbidden();
        $this->send($device, 'PUT', self::URL, ['enabled' => true])->assertForbidden();
        $this->assertFalse(app(MaintenanceMode::class)->active());
    }

    public function test_an_administrator_switches_it_on_and_off_and_the_change_is_recorded(): void
    {
        $admin = $this->makeUser('admin');
        $device = $this->browserLogin($admin);
        $until = now()->addHours(3)->startOfSecond();

        $this->send($device, 'PUT', self::URL, [
            'enabled' => true,
            'message' => 'Upgrade',
            'messages' => ['fr' => 'Mise à jour', 'en' => null],
            'until' => $until->toIso8601String(),
        ])->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.message', 'Upgrade')
            ->assertJsonPath('data.messages.fr', 'Mise à jour')
            ->assertJsonPath('data.messages.en', null);

        $this->assertMaintenance($this->guest('GET', '/api/user-menus', ['Accept-Language' => 'fr']))->assertJsonPath('message', 'Mise à jour');
        $this->send($device, 'GET', self::URL)->assertOk()->assertJsonPath('data.active', true);

        $this->send($device, 'PUT', self::URL, ['enabled' => false])->assertOk()->assertJsonPath('data.active', false);
        $this->send($device, 'GET', '/api/user-menus')->assertOk();

        $activity = Activity::query()->where('log_name', 'studio')->where('event', 'maintenance.updated')->oldest('id')->firstOrFail();
        $this->assertSame($admin->id, $activity->causer_id);
        $this->assertTrue($activity->getExtraProperty('enabled'));
        $this->assertSame(2, Activity::query()->where('event', 'maintenance.updated')->count());
        $this->assertSame(1, DB::table('platform_settings')->where('key', MaintenanceMode::ROW)->count());
    }

    public function test_the_write_needs_a_recent_authentication(): void
    {
        $device = $this->browserLogin($this->makeUser('admin'));

        $this->travel(10)->minutes();
        $this->send($device, 'GET', self::URL)->assertOk();
        $this->send($device, 'PUT', self::URL, ['enabled' => true])->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->assertFalse(app(MaintenanceMode::class)->active());

        $this->send($device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->send($device, 'PUT', self::URL, ['enabled' => true])->assertOk();
    }

    public function test_the_write_is_validated(): void
    {
        $device = $this->browserLogin($this->makeUser('admin'));

        $this->send($device, 'PUT', self::URL, [])->assertStatus(422)->assertJsonValidationErrors('enabled');
        $this->send($device, 'PUT', self::URL, ['enabled' => true, 'until' => now()->subHour()->toIso8601String()])->assertStatus(422)->assertJsonValidationErrors('until');
        $this->send($device, 'PUT', self::URL, ['enabled' => false, 'scheduled_at' => now()->subHour()->toIso8601String()])->assertStatus(422)->assertJsonValidationErrors('scheduled_at');
        $this->send($device, 'PUT', self::URL, [
            'enabled' => false,
            'scheduled_at' => now()->addHours(3)->toIso8601String(),
            'until' => now()->addHours(2)->toIso8601String(),
        ])->assertStatus(422)->assertJsonValidationErrors('until');
        $this->send($device, 'PUT', self::URL, ['enabled' => true, 'message' => str_repeat('x', 1001)])->assertStatus(422)->assertJsonValidationErrors('message');
        $this->send($device, 'PUT', self::URL, ['enabled' => 'maybe'])->assertStatus(422);

        $this->assertFalse(app(MaintenanceMode::class)->active());
    }

    public function test_an_unreadable_stored_value_leaves_the_maintenance_off(): void
    {
        DB::table('platform_settings')->insert(['key' => MaintenanceMode::ROW, 'value' => '{not json', 'updated_at' => now()]);
        Cache::flush();

        $this->assertFalse(app(MaintenanceMode::class)->active());
        $this->guest('GET', '/api/settings')->assertOk()->assertJsonPath('maintenance.active', false);
    }
}
