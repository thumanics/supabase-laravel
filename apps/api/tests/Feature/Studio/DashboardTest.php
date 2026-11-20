<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\AlertRule;
use App\Models\AlertState;
use App\Models\Payment;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Studio\Advisor\AdvisorService;
use App\Services\Studio\PlatformFeatures;
use App\Services\Studio\Reports\TrafficReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * GET /api/studio/dashboard: the blocks of the home page of an administrator,
 * each computed on its own, cached a minute, absent when its brick is off.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/studio/dashboard';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Role::findOrCreate('admin', 'api');
        Role::findOrCreate('user', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_a_guest_is_refused_and_a_member_gets_403(): void
    {
        $this->getJson(self::URL)->assertStatus(401);

        Sanctum::actingAs($this->makeUser('user'));
        $this->getJson(self::URL)->assertStatus(403);
    }

    public function test_an_administrator_gets_every_block(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));
        $this->seedFigures();

        $data = $this->getJson(self::URL)->assertOk()->assertJsonPath('data.period', '7d')->json('data');

        foreach (['alerts', 'traffic', 'payments', 'accounting', 'sms', 'backups', 'advisor', 'database', 'sync', 'maintenance'] as $block) {
            $this->assertArrayHasKey($block, $data, $block);
            $this->assertArrayHasKey('available', $data[$block], $block);
        }
        foreach (['alerts', 'traffic', 'payments', 'accounting', 'sms', 'backups', 'advisor', 'database', 'maintenance'] as $block) {
            $this->assertTrue($data[$block]['available'], $block);
        }

        $this->assertSame(1, $data['alerts']['firing']);
        $this->assertSame('critical', $data['alerts']['most_severe']['severity']);
        $this->assertSame([['currency' => 'XOF', 'amount' => 7000, 'payments' => 2, 'exponent' => 0]], $data['payments']['collected']);
        $this->assertSame(1, $data['payments']['pending']);
        $this->assertSame(0, $data['accounting']['drafts']);
        $this->assertSame(1, $data['sms']['failed']);
        $this->assertSame(1, $data['sms']['sent']);
        $this->assertTrue($data['backups']['stale']);
        $this->assertFalse($data['maintenance']['active']);
        $this->assertArrayNotHasKey('recipient', $data['sms']);
        $this->assertStringNotContainsString('+225', (string) json_encode($data));
    }

    public function test_the_advisor_is_read_from_its_cache_and_never_computed(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $empty = $this->getJson(self::URL)->assertOk()->json('data.advisor');
        $this->assertFalse($empty['cached']);
        $this->assertFalse(Cache::has(AdvisorService::CACHE_KEY));

        Cache::flush();
        Cache::put(AdvisorService::CACHE_KEY, [
            'checked_at' => now()->toIso8601String(),
            'findings' => [
                ['rule' => 'a', 'object' => 'x', 'severity' => 'critical'],
                ['rule' => 'b', 'object' => 'y', 'severity' => 'warning'],
                ['rule' => 'b', 'object' => 'z', 'severity' => 'warning'],
            ],
        ], 60);

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.advisor.cached', true)
            ->assertJsonPath('data.advisor.critical', 1)
            ->assertJsonPath('data.advisor.warning', 2);
    }

    public function test_a_failing_block_does_not_break_the_others(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));
        $this->mock(TrafficReport::class, function ($mock): void {
            $mock->shouldReceive('report')->andThrow(new RuntimeException('boom secret-host'));
        });
        $this->seedFigures();

        $response = $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.traffic', ['available' => false])
            ->assertJsonPath('data.alerts.available', true)
            ->assertJsonPath('data.payments.available', true);

        $this->assertStringNotContainsString('secret-host', $response->getContent());
    }

    public function test_the_block_of_a_brick_that_is_off_is_absent(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));
        $features = app(PlatformFeatures::class);
        $features->switch('payments', PlatformFeatures::OFF);
        $features->switch('accounting', PlatformFeatures::OFF);

        $data = $this->getJson(self::URL)->assertOk()->json('data');

        $this->assertArrayNotHasKey('payments', $data);
        $this->assertArrayNotHasKey('accounting', $data);
        $this->assertArrayHasKey('sms', $data);
        $this->assertSame('off', $data['features']['payments']);
    }

    public function test_the_period_is_validated_and_applied(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));
        $this->seedFigures();
        Payment::query()->update(['paid_at' => now()->subDays(3)]);

        $this->getJson(self::URL.'?period=1y')->assertStatus(422)->assertJsonValidationErrors(['period']);

        $day = $this->getJson(self::URL.'?period=24h')->assertOk()->assertJsonPath('data.period', '24h')->json('data');
        $this->assertSame([], $day['payments']['collected']);
        $this->assertSame('24h', $day['traffic']['covers']);

        $month = $this->getJson(self::URL.'?period=30d')->assertOk()->assertJsonPath('data.period', '30d')->json('data');
        $this->assertSame(7000, $month['payments']['collected'][0]['amount']);
        $this->assertSame('7d', $month['traffic']['covers']);
    }

    public function test_the_answer_is_cached_for_a_minute(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.sms.failed', 0);
        $this->seedFigures();

        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.sms.failed', 0);
        Cache::flush();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.sms.failed', 1);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $user->assignRole($role);

        return $user;
    }

    private function seedFigures(): void
    {
        $rule = AlertRule::query()->create([
            'name' => 'Erreurs 5xx', 'enabled' => true, 'metric' => 'api_5xx_rate', 'comparator' => '>', 'threshold' => 5,
            'window_minutes' => 5, 'for_minutes' => 0, 'severity' => 'critical', 'channels' => [], 'repeat_minutes' => 0,
        ]);
        AlertState::query()->create(['rule_id' => $rule->id, 'state' => AlertState::FIRING, 'reading' => 'value', 'since' => now()->subMinutes(10)]);

        foreach ([3000, 4000] as $amount) {
            $this->payment(['amount' => $amount]);
        }
        $this->payment(['status' => Payment::PENDING, 'paid_at' => null]);

        $sms = new SmsMessage(['provider' => 'android_gateway', 'recipient_masked' => '+33*******78', 'recipient_hash' => 'h', 'purpose' => SmsMessage::OTHER, 'status' => SmsMessage::FAILED, 'attempts' => 1]);
        $sms->created_at = now();
        $sms->save();
        $sent = new SmsMessage(['provider' => 'android_gateway', 'recipient_masked' => '+33*******79', 'recipient_hash' => 'i', 'purpose' => SmsMessage::OTHER, 'status' => SmsMessage::SENT, 'attempts' => 1]);
        $sent->created_at = now();
        $sent->save();
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private function payment(array $attrs = []): Payment
    {
        return Payment::create($attrs + [
            'user_id' => User::factory()->create()->id,
            'provider' => 'wave',
            'status' => Payment::SUCCEEDED,
            'amount' => 5000,
            'currency' => 'XOF',
            'idempotency_key' => 'k-'.Str::random(20),
            'request_hash' => hash('sha256', Str::random(10)),
            'reference' => 'P'.strtoupper(Str::random(15)),
            'paid_at' => now(),
        ]);
    }
}
