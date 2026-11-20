<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Mail\AlertMail;
use App\Models\AlertChannel;
use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\AlertSilence;
use App\Models\AlertState;
use App\Models\User;
use App\Notifications\UserSpecificNotification;
use App\Services\Studio\Alerts\AlertEvaluator;
use App\Services\Studio\Alerts\AlertNotifier;
use App\Services\Studio\Alerts\MetricCatalogue;
use App\Services\Studio\Alerts\MetricReader;
use App\Services\Studio\LogDrains\HostResolver;
use App\Services\Studio\PlatformSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Auth\Contracts\SmsSender;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Alerts: access, validation, secrets that never come back, the
 * channels, the state machine of the rules (pending, for, firing, resolve,
 * repeat, silence, unknown) and the history.
 */
class AlertsTest extends AuthTestCase
{
    private const URL = '/api/studio/alerts';

    private const WEBHOOK = 'https://hooks.example.com/services/T000/B000/XXXSECRETTOKENXXX?sig=abc123';

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    private FakeAlertMetricReader $reader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'hooks.example.com' => ['93.184.216.34'],
                    'meta.example.com' => ['169.254.169.254'],
                    default => [],
                };
            }
        });

        $this->reader = new FakeAlertMetricReader;
        $this->app->instance(MetricReader::class, $this->reader);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_only_an_administrator_uses_the_screen(): void
    {
        $this->assertSame(401, $this->send($this->device, 'GET', self::URL)->status());

        $this->actAs('user');

        foreach ([self::URL, self::URL.'/metrics', self::URL.'/events'] as $url) {
            $this->send($this->device, 'GET', $url)->assertForbidden();
        }
        $this->send($this->device, 'POST', self::URL.'/rules', $this->rulePayload())->assertForbidden();
        $this->send($this->device, 'POST', self::URL.'/silences', ['until' => now()->addDay()->toIso8601String(), 'reason' => 'x'])->assertForbidden();
    }

    public function test_the_migration_seeds_the_default_rules_and_an_in_app_channel(): void
    {
        $this->actAs('admin');

        $response = $this->send($this->device, 'GET', self::URL)->assertOk()
            ->assertJsonCount(9, 'data.rules')
            ->assertJsonCount(1, 'data.channels')
            ->assertJsonPath('data.channels.0.type', 'in_app')
            ->assertJsonPath('data.meta.retention_days', 90);

        $this->assertCount(count(MetricCatalogue::keys()), $response->json('data.meta.metrics'));
        $this->assertSame(17, count(MetricCatalogue::keys()));
        $this->assertTrue(collect($response->json('data.rules'))->take(6)->every(fn (array $rule): bool => $rule['enabled']));
        // The two rules about the text messages wait for an administrator to switch them on.
        $this->assertTrue(collect($response->json('data.rules'))->slice(6)->every(fn (array $rule): bool => ! $rule['enabled']));
        $names = collect($response->json('data.rules'))->pluck('metric')->all();
        $this->assertSame(['api_5xx_rate', 'api_p95_latency_ms', 'db_connections_percent', 'failed_jobs', 'backup_age_hours', 'replica_lag_seconds', 'sms_failure_rate', 'sms_gateway_offline_minutes', 'payment_failure_rate'], $names);
    }

    public function test_a_rule_is_created_updated_and_deleted_with_an_audit_trail(): void
    {
        $admin = $this->actAs('admin');
        $channel = (int) AlertChannel::query()->value('id');

        $created = $this->send($this->device, 'POST', self::URL.'/rules', $this->rulePayload(['channels' => [$channel]]))->assertCreated()
            ->assertJsonPath('data.metric', 'api_4xx_rate')
            ->assertJsonPath('data.unit', '%')
            ->assertJsonPath('data.status.display', 'ok');
        $id = (int) $created->json('data.id');

        $logged = Activity::query()->where('event', 'alert_rule.created')->first();
        $this->assertNotNull($logged);
        $this->assertSame($admin->id, $logged->causer_id);

        $this->send($this->device, 'PUT', self::URL.'/rules/'.$id, ['threshold' => 12.5, 'enabled' => false])->assertOk()
            ->assertJsonPath('data.threshold', 12.5)->assertJsonPath('data.status.display', 'disabled');
        $this->assertNotNull(Activity::query()->where('event', 'alert_rule.updated')->first());

        $this->send($this->device, 'DELETE', self::URL.'/rules/'.$id)->assertNoContent();
        $this->assertNull(AlertRule::query()->find($id));
        $this->assertNotNull(Activity::query()->where('event', 'alert_rule.deleted')->first());
    }

    public function test_a_rule_is_validated(): void
    {
        $this->actAs('admin');

        foreach ([
            ['metric' => 'nope'],
            ['comparator' => '='],
            ['severity' => 'fatal'],
            ['window_minutes' => 0],
            ['for_minutes' => -1],
            ['threshold' => 'abc'],
            ['channels' => [999999]],
            ['name' => "two\nlines"],
        ] as $override) {
            $this->send($this->device, 'POST', self::URL.'/rules', $this->rulePayload($override))->assertStatus(422);
        }

        $this->send($this->device, 'POST', self::URL.'/rules', $this->rulePayload(['name' => AlertRule::query()->value('name')]))
            ->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_writes_need_a_recent_authentication(): void
    {
        $this->actAs('admin');
        $this->travel(10)->minutes();

        $this->send($this->device, 'GET', self::URL)->assertOk();
        $this->send($this->device, 'POST', self::URL.'/rules', $this->rulePayload())->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->send($this->device, 'PUT', self::URL.'/rules/'.AlertRule::query()->value('id'), ['enabled' => false])->assertStatus(403);
        $this->send($this->device, 'POST', self::URL.'/channels/'.AlertChannel::query()->value('id').'/test')->assertStatus(403);
        $this->send($this->device, 'POST', self::URL.'/silences', ['until' => now()->addDay()->toIso8601String(), 'reason' => 'x'])->assertStatus(403);
    }

    public function test_a_webhook_url_is_encrypted_never_returned_and_never_logged(): void
    {
        $this->actAs('admin');

        $response = $this->send($this->device, 'POST', self::URL.'/channels', [
            'name' => 'Slack ops',
            'type' => 'webhook',
            'settings' => ['preset' => 'slack', 'header_name' => 'X-Token'],
            'secrets' => ['url' => self::WEBHOOK, 'header_value' => 'hdr-secret-777'],
        ])->assertCreated()
            ->assertJsonPath('data.settings.host', 'hooks.example.com')
            ->assertJsonPath('data.settings.preset', 'slack')
            ->assertJsonPath('data.secrets_configured', ['url', 'header_value']);

        foreach ([$response->getContent(), $this->send($this->device, 'GET', self::URL)->getContent(), json_encode(DB::table('alert_channels')->where('name', 'Slack ops')->first()), json_encode(Activity::query()->where('event', 'alert_channel.created')->first()->properties)] as $body) {
            $this->assertStringNotContainsString('XXXSECRETTOKENXXX', (string) $body);
            $this->assertStringNotContainsString('hdr-secret-777', (string) $body);
            $this->assertStringNotContainsString('abc123', (string) $body);
        }

        $stored = AlertChannel::query()->where('name', 'Slack ops')->first();
        $this->assertSame(self::WEBHOOK, $stored->secretValues()['url']);

        $id = $stored->id;
        $this->send($this->device, 'PUT', self::URL.'/channels/'.$id, ['name' => 'Slack ops 2'])->assertOk()->assertJsonPath('data.secrets_configured', ['url', 'header_value']);
        $this->assertSame(self::WEBHOOK, AlertChannel::query()->find($id)->secretValues()['url']);

        // Another URL never inherits the stored header value: typed again.
        $this->send($this->device, 'PUT', self::URL.'/channels/'.$id, ['secrets' => ['url' => 'https://hooks.example.com/services/other']])
            ->assertStatus(422)->assertJsonValidationErrors('secrets.header_value');
        $this->assertSame(self::WEBHOOK, AlertChannel::query()->find($id)->secretValues()['url']);
        $this->send($this->device, 'PUT', self::URL.'/channels/'.$id, ['secrets' => ['url' => 'https://hooks.example.com/services/other', 'header_value' => 'hdr-new-888']])
            ->assertOk();
        $this->assertSame('hdr-new-888', AlertChannel::query()->find($id)->secretValues()['header_value']);
    }

    public function test_a_webhook_address_is_checked(): void
    {
        $this->actAs('admin');
        $base = ['name' => 'Hook', 'type' => 'webhook'];

        $this->send($this->device, 'POST', self::URL.'/channels', $base)->assertStatus(422)->assertJsonValidationErrors('secrets.url');
        $this->send($this->device, 'POST', self::URL.'/channels', $base + ['secrets' => ['url' => 'ftp://hooks.example.com/x']])->assertStatus(422);
        $this->send($this->device, 'POST', self::URL.'/channels', $base + ['secrets' => ['url' => 'https://u:p@hooks.example.com/x']])->assertStatus(422);
        $this->send($this->device, 'POST', self::URL.'/channels', $base + ['secrets' => ['url' => 'https://meta.example.com/x']])->assertStatus(422);
        $this->send($this->device, 'POST', self::URL.'/channels', $base + ['secrets' => ['url' => 'http://169.254.169.254/latest']])->assertStatus(422);
        $this->send($this->device, 'POST', self::URL.'/channels', $base + ['secrets' => ['url' => 'https://nowhere.example.com/x']])->assertStatus(422);

        $this->assertSame(1, AlertChannel::query()->count());
    }

    public function test_email_and_sms_channels_are_validated(): void
    {
        $this->actAs('admin');

        $this->send($this->device, 'POST', self::URL.'/channels', ['name' => 'Mail', 'type' => 'email'])->assertStatus(422);
        $this->send($this->device, 'POST', self::URL.'/channels', ['name' => 'Mail', 'type' => 'email', 'settings' => ['recipients' => ['not-an-email']]])->assertStatus(422);
        $this->send($this->device, 'POST', self::URL.'/channels', ['name' => 'Mail', 'type' => 'email', 'settings' => ['recipients' => ['ops@example.com']]])->assertCreated();
        $this->send($this->device, 'POST', self::URL.'/channels', ['name' => 'Sms', 'type' => 'sms', 'settings' => ['phones' => ['0612345678']]])->assertStatus(422);
        $this->send($this->device, 'POST', self::URL.'/channels', ['name' => 'Sms', 'type' => 'sms', 'settings' => ['phones' => ['+33612345678']]])->assertCreated();
        $this->send($this->device, 'PUT', self::URL.'/channels/'.AlertChannel::query()->where('name', 'Sms')->value('id'), ['type' => 'email'])->assertStatus(422);
    }

    public function test_the_test_action_reaches_each_kind_of_channel(): void
    {
        Mail::fake();
        Http::fake(['hooks.example.com/*' => Http::response('ok', 200)]);
        $sms = new FakeAlertSms;
        $this->app->instance(SmsSender::class, $sms);
        $this->actAs('admin');

        $mail = $this->makeChannel('email', ['recipients' => ['ops@example.com']]);
        $sender = $this->makeChannel('sms', ['phones' => ['+33612345678']]);
        $hook = $this->makeChannel('webhook', ['preset' => 'teams', 'header_name' => 'X-Token'], ['url' => self::WEBHOOK, 'header_value' => 'hdr']);

        $this->send($this->device, 'POST', self::URL.'/channels/'.$mail->id.'/test')->assertOk()->assertJsonPath('data.ok', true);
        Mail::assertSent(AlertMail::class);

        $this->send($this->device, 'POST', self::URL.'/channels/'.$sender->id.'/test')->assertOk()->assertJsonPath('data.ok', true);
        $this->assertSame(['+33612345678'], array_column($sms->sent, 0));

        $this->send($this->device, 'POST', self::URL.'/channels/'.$hook->id.'/test')->assertOk()->assertJsonPath('data.ok', true);
        Http::assertSent(function (Request $request): bool {
            return str_starts_with($request->url(), 'https://hooks.example.com/services/')
                && $request->hasHeader('X-Token', 'hdr')
                && ($request->data()['type'] ?? null) === 'message'
                && isset($request->data()['attachments'][0]['content']['body']);
        });

        $in = AlertChannel::query()->where('type', 'in_app')->first();
        $this->send($this->device, 'POST', self::URL.'/channels/'.$in->id.'/test')->assertOk()->assertJsonPath('data.ok', true);
        Notification::assertSentTo(User::query()->role('admin')->get(), UserSpecificNotification::class);

        $this->assertTrue((bool) $hook->refresh()->last_test_ok);
        $this->assertNotNull(Activity::query()->where('event', 'alert_channel.tested')->first());
    }

    public function test_a_failing_webhook_is_reported_without_its_address(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('boom', 500)]);
        $this->actAs('admin');
        $hook = $this->makeChannel('webhook', ['preset' => 'generic'], ['url' => self::WEBHOOK]);

        $response = $this->send($this->device, 'POST', self::URL.'/channels/'.$hook->id.'/test')->assertOk()->assertJsonPath('data.ok', false);

        $this->assertStringNotContainsString('XXXSECRETTOKENXXX', $response->getContent());
        $this->assertFalse((bool) $hook->refresh()->last_test_ok);
    }

    public function test_the_presets_shape_the_payload(): void
    {
        $notifier = app(AlertNotifier::class);
        $message = $notifier->testMessage();

        $this->assertArrayHasKey('text', $notifier->payload('slack', $message));
        $this->assertArrayHasKey('embeds', $notifier->payload('discord', $message));
        $this->assertSame('message', $notifier->payload('teams', $message)['type']);
        $this->assertSame('test', $notifier->payload('generic', $message)['event']);
    }

    public function test_the_state_machine_goes_pending_firing_repeats_and_resolves(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::now());
        $mail = $this->makeChannel('email', ['recipients' => ['ops@example.com']]);
        $rule = $this->makeRule(['for_minutes' => 3, 'repeat_minutes' => 30, 'channels' => [$mail->id]]);

        $this->reader->set(10.0);

        $this->tick();
        $this->assertSame('pending', $this->state($rule)->state);
        $this->tick();
        $this->assertSame('pending', $this->state($rule)->state);
        Mail::assertNothingQueued();

        $this->tick();
        $this->assertSame('firing', $this->state($rule)->state);
        $this->assertSame(1, AlertEvent::query()->where('type', 'fired')->count());
        $this->assertSame(1, AlertEvent::query()->where('type', 'notified')->count());
        Mail::assertQueued(AlertMail::class, 1);

        $this->tick();
        $this->tick();
        Mail::assertQueued(AlertMail::class, 1);

        Carbon::setTestNow(Carbon::now()->addMinutes(30));
        $this->tick();
        Mail::assertQueued(AlertMail::class, 2);
        $this->assertSame(2, AlertEvent::query()->where('type', 'notified')->count());
        $this->assertSame(1, AlertEvent::query()->where('type', 'fired')->count());

        $this->reader->set(1.0);
        $this->tick();
        $this->assertSame('firing', $this->state($rule)->state);
        $this->assertSame(0, AlertEvent::query()->where('type', 'resolved')->count());

        $this->tick();
        $this->assertSame('ok', $this->state($rule)->state);
        $this->assertSame(1, AlertEvent::query()->where('type', 'resolved')->count());
        Mail::assertQueued(AlertMail::class, 3);
    }

    public function test_a_breach_that_does_not_hold_returns_to_ok_without_noise(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::now());
        $mail = $this->makeChannel('email', ['recipients' => ['ops@example.com']]);
        $rule = $this->makeRule(['for_minutes' => 3, 'channels' => [$mail->id]]);

        $this->reader->set(10.0);
        $this->tick();
        $this->tick();
        $this->reader->set(1.0);
        $this->tick();
        $this->assertSame('ok', $this->state($rule)->state);
        $this->assertSame(0, $this->state($rule)->breach_count);

        $this->reader->set(10.0);
        $this->tick();
        $this->tick();
        $this->assertSame('pending', $this->state($rule)->state);
        $this->assertSame(0, AlertEvent::query()->count());
        Mail::assertNothingQueued();
    }

    public function test_an_unknown_metric_changes_nothing_and_notifies_nobody(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::now());
        $mail = $this->makeChannel('email', ['recipients' => ['ops@example.com']]);
        $rule = $this->makeRule(['for_minutes' => 2, 'channels' => [$mail->id]]);

        $this->reader->set(10.0);
        $this->tick();
        $this->reader->unknown();
        $this->tick();
        $this->tick();

        $state = $this->state($rule);
        $this->assertSame('pending', $state->state);
        $this->assertSame('unknown', $state->reading);
        $this->assertSame(0, AlertEvent::query()->count());

        $this->actAs('admin');
        $listed = collect($this->send($this->device, 'GET', self::URL)->json('data.rules'))->firstWhere('id', $rule->id);
        $this->assertSame('unknown', $listed['status']['display']);

        $this->reader->set(10.0);
        $this->tick();
        $this->assertSame('firing', $this->state($rule)->state);
        $this->reader->unknown();
        $this->tick();
        $this->assertSame('firing', $this->state($rule)->state);
        Mail::assertQueued(AlertMail::class, 1);
    }

    public function test_a_metric_that_does_not_apply_resolves_a_firing_rule(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::now());
        $mail = $this->makeChannel('email', ['recipients' => ['ops@example.com']]);
        $rule = $this->makeRule(['for_minutes' => 0, 'channels' => [$mail->id]]);

        $this->reader->set(10.0);
        $this->tick();
        $this->assertSame('firing', $this->state($rule)->state);

        $this->reader->notApplicable();
        $this->tick();
        $this->assertSame('ok', $this->state($rule)->state);
        $this->assertSame('na', $this->state($rule)->reading);
        $this->assertSame(1, AlertEvent::query()->where('type', 'resolved')->count());
    }

    public function test_comparators(): void
    {
        $rule = new AlertRule(['comparator' => '>=', 'threshold' => 5.0]);
        $this->assertTrue($rule->breached(5.0));
        $this->assertFalse($rule->breached(4.9));
        $rule->comparator = '<';
        $this->assertTrue($rule->breached(4.9));
        $this->assertFalse($rule->breached(5.0));
        $rule->comparator = '<=';
        $this->assertTrue($rule->breached(5.0));
        $rule->comparator = '>';
        $this->assertFalse($rule->breached(5.0));
    }

    public function test_a_silence_suppresses_notifications_but_not_events(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::now());
        $mail = $this->makeChannel('email', ['recipients' => ['ops@example.com']]);
        $rule = $this->makeRule(['for_minutes' => 0, 'repeat_minutes' => 10, 'channels' => [$mail->id]]);

        $admin = $this->actAs('admin');
        $this->send($this->device, 'POST', self::URL.'/silences', ['rule_id' => $rule->id, 'until' => now()->addHour()->toIso8601String(), 'reason' => 'Maintenance'])
            ->assertCreated()->assertJsonPath('data.reason', 'Maintenance');
        $this->assertNotNull(Activity::query()->where('event', 'alert_silence.created')->where('causer_id', $admin->id)->first());

        $listed = collect($this->send($this->device, 'GET', self::URL)->json('data.rules'))->firstWhere('id', $rule->id);
        $this->assertTrue($listed['silenced']);

        $this->reader->set(10.0);
        $this->tick();
        $this->assertSame('firing', $this->state($rule)->state);
        $this->assertSame(1, AlertEvent::query()->where('type', 'fired')->count());
        $this->assertSame('silenced', AlertEvent::query()->where('type', 'fired')->value('detail'));
        Mail::assertNothingQueued();

        Carbon::setTestNow(Carbon::now()->addMinutes(20));
        $this->tick();
        Mail::assertNothingQueued();

        Carbon::setTestNow(Carbon::now()->addHour());
        $this->tick();
        Mail::assertQueued(AlertMail::class, 1);
    }

    public function test_a_global_silence_covers_every_rule_and_can_be_ended(): void
    {
        Mail::fake();
        $mail = $this->makeChannel('email', ['recipients' => ['ops@example.com']]);
        $rule = $this->makeRule(['for_minutes' => 0, 'channels' => [$mail->id]]);
        $this->actAs('admin');

        $id = (int) $this->send($this->device, 'POST', self::URL.'/silences', ['until' => now()->addHour()->toIso8601String(), 'reason' => 'Release'])->assertCreated()->json('data.id');
        $this->assertTrue(AlertSilence::covers($rule));

        $this->send($this->device, 'POST', self::URL.'/silences', ['until' => now()->subHour()->toIso8601String(), 'reason' => 'Past'])->assertStatus(422);
        $this->send($this->device, 'POST', self::URL.'/silences', ['rule_id' => 99999, 'until' => now()->addHour()->toIso8601String(), 'reason' => 'x'])->assertStatus(422);
        $this->send($this->device, 'POST', self::URL.'/silences', ['until' => now()->addHour()->toIso8601String(), 'reason' => ''])->assertStatus(422);

        $this->send($this->device, 'DELETE', self::URL.'/silences/'.$id)->assertNoContent();
        $this->assertFalse(AlertSilence::covers($rule));
    }

    public function test_a_failing_channel_is_recorded_and_never_stops_the_run(): void
    {
        Mail::fake();
        Http::fake(['hooks.example.com/*' => Http::response('nope', 500)]);
        Carbon::setTestNow(Carbon::now());
        $hook = $this->makeChannel('webhook', ['preset' => 'generic'], ['url' => self::WEBHOOK]);
        $mail = $this->makeChannel('email', ['recipients' => ['ops@example.com']]);
        $rule = $this->makeRule(['for_minutes' => 0, 'channels' => [$hook->id, $mail->id]]);

        $this->reader->set(10.0);
        $this->artisan('alerts:evaluate')->assertSuccessful();

        $failed = AlertEvent::query()->where('type', 'notify_failed')->first();
        $this->assertNotNull($failed);
        $this->assertSame($hook->id, $failed->channel_id);
        $this->assertStringNotContainsString('XXXSECRETTOKENXXX', (string) $failed->detail);
        $this->assertSame(1, AlertEvent::query()->where('type', 'notified')->count());
        $this->assertNotNull($this->state($rule)->last_notified_at);
    }

    public function test_when_nothing_is_delivered_it_is_retried_later(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('nope', 500)]);
        Carbon::setTestNow(Carbon::now());
        $hook = $this->makeChannel('webhook', ['preset' => 'generic'], ['url' => self::WEBHOOK]);
        $rule = $this->makeRule(['for_minutes' => 0, 'repeat_minutes' => 0, 'channels' => [$hook->id]]);

        $this->reader->set(10.0);
        $this->tick();
        $this->assertSame(1, AlertEvent::query()->where('type', 'notify_failed')->count());
        $this->assertNull($this->state($rule)->last_notified_at);

        $this->tick();
        $this->assertSame(1, AlertEvent::query()->where('type', 'notify_failed')->count());

        Carbon::setTestNow(Carbon::now()->addMinutes(6));
        $this->tick();
        $this->assertSame(2, AlertEvent::query()->where('type', 'notify_failed')->count());
    }

    public function test_a_disabled_rule_is_not_evaluated_and_starts_again_from_ok(): void
    {
        Carbon::setTestNow(Carbon::now());
        $rule = $this->makeRule(['for_minutes' => 0]);
        $this->reader->set(10.0);
        $this->tick();
        $this->assertSame('firing', $this->state($rule)->state);

        $rule->update(['enabled' => false]);
        $this->tick();
        $this->assertSame('ok', $this->state($rule)->state);
        $this->assertSame(1, AlertEvent::query()->where('type', 'fired')->count());
    }

    public function test_the_history_is_filtered_and_purged_after_the_retention(): void
    {
        $this->actAs('admin');
        $rule = $this->makeRule(['for_minutes' => 0, 'severity' => 'critical']);
        $this->reader->set(10.0);
        Carbon::setTestNow(Carbon::now());
        $this->tick();

        $old = AlertEvent::query()->create(['rule_id' => $rule->id, 'rule_name' => 'Old', 'type' => 'fired', 'severity' => 'info', 'metric' => 'failed_jobs', 'created_at' => now()->subDays(91)]);
        $this->assertNotNull($old);

        $this->send($this->device, 'GET', self::URL.'/events')->assertOk()->assertJsonPath('data.meta.total', 2);
        $this->send($this->device, 'GET', self::URL.'/events?severity=critical')->assertOk()->assertJsonPath('data.meta.total', 1);
        $this->send($this->device, 'GET', self::URL.'/events?type=resolved')->assertOk()->assertJsonPath('data.meta.total', 0);
        $this->send($this->device, 'GET', self::URL.'/events?rule_id='.$rule->id)->assertOk()->assertJsonPath('data.meta.total', 2);

        $this->tick();
        $this->assertSame(1, AlertEvent::query()->count());
    }

    public function test_the_command_leaves_the_heartbeat_the_health_check_reads(): void
    {
        $this->assertNull(Cache::get(AlertEvaluator::HEARTBEAT_KEY));

        Artisan::call('alerts:evaluate');

        $this->assertNotNull(Cache::get(AlertEvaluator::HEARTBEAT_KEY));
    }

    public function test_the_catalogue_endpoint_gives_the_current_values(): void
    {
        $this->actAs('admin');
        $this->reader->set(42.0);

        $response = $this->send($this->device, 'GET', self::URL.'/metrics')->assertOk();

        $this->assertCount(17, $response->json('data'));
        $this->assertSame(42.0, (float) $response->json('data.0.value'));
        $this->assertSame('%', $response->json('data.0.unit'));
    }

    public function test_the_alert_settings_are_platform_settings(): void
    {
        $registry = PlatformSettings::registry();

        $this->assertSame('studio.alerts.enabled', $registry['alerts_enabled']['config']);
        $this->assertSame('alerts', $registry['alerts_retention_days']['group']);
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }

    private function tick(): void
    {
        app(AlertEvaluator::class)->run();
        Carbon::setTestNow(Carbon::now()->addMinute());
    }

    private function state(AlertRule $rule): AlertState
    {
        return AlertState::query()->findOrFail($rule->id);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, string>  $secrets
     */
    private function makeChannel(string $type, array $settings = [], array $secrets = []): AlertChannel
    {
        $channel = new AlertChannel(['name' => $type.'-'.uniqid(), 'type' => $type, 'enabled' => true, 'settings' => $settings]);
        $channel->setSecretValues($secrets);
        $channel->save();

        return $channel;
    }

    /**
     * A rule of its own: the seeded ones are removed so that only it runs.
     *
     * @param  array<string, mixed>  $override
     */
    private function makeRule(array $override = []): AlertRule
    {
        AlertRule::query()->delete();

        return AlertRule::query()->create($override + [
            'name' => 'Test rule',
            'enabled' => true,
            'metric' => 'api_5xx_rate',
            'comparator' => '>',
            'threshold' => 5,
            'window_minutes' => 5,
            'for_minutes' => 0,
            'severity' => 'warning',
            'channels' => [],
            'repeat_minutes' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function rulePayload(array $override = []): array
    {
        return $override + [
            'name' => 'My rule',
            'metric' => 'api_4xx_rate',
            'comparator' => '>',
            'threshold' => 20,
            'window_minutes' => 10,
            'for_minutes' => 2,
            'severity' => 'warning',
            'channels' => [],
            'repeat_minutes' => 60,
            'notes' => 'Because',
        ];
    }
}

/**
 * A metric reader whose answer the test decides.
 */
class FakeAlertMetricReader extends MetricReader
{
    /** @var array{status: string, value: float|null} */
    private array $answer = ['status' => 'value', 'value' => 0.0];

    public function __construct() {}

    public function set(float $value): void
    {
        $this->answer = ['status' => 'value', 'value' => $value];
    }

    public function unknown(): void
    {
        $this->answer = ['status' => 'unknown', 'value' => null];
    }

    public function notApplicable(): void
    {
        $this->answer = ['status' => 'na', 'value' => null];
    }

    public function read(string $metric, int $windowMinutes, bool $sample = false): array
    {
        return $this->answer;
    }
}

class FakeAlertSms implements SmsSender
{
    /** @var list<array{0: string, 1: string}> */
    public array $sent = [];

    public function send(string $phone, string $message): void
    {
        if ($phone === '') {
            throw new RuntimeException('no phone');
        }

        $this->sent[] = [$phone, $message];
    }
}
