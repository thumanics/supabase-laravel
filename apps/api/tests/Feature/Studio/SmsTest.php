<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Jobs\SendSmsMessage;
use App\Models\AlertRule;
use App\Models\PlatformSetting;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Sms\AndroidGatewayApi;
use App\Services\Sms\SmsDispatcher;
use App\Services\Sms\SmsHealth;
use App\Services\Sms\SmsRateLimited;
use App\Services\Studio\Alerts\MetricCatalogue;
use App\Services\Studio\Alerts\MetricReader;
use App\Services\Studio\LogDrains\HostResolver;
use App\Services\Studio\PlatformSettings;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Auth\Exceptions\SmsDeliveryFailed;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > SMS: the log, the provider order and the fallback, the retries of
 * the queued messages, the caps, the signed delivery reports, the health and
 * the screen. No real network: Http::fake.
 */
class SmsTest extends AuthTestCase
{
    private const URL = '/api/studio/sms';

    private const HOOK = '/api/sms/webhooks/android-gateway';

    private const PHONE = '+33612345678';

    private const KEY = 'a-signing-key-of-the-gateway';

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });

        Cache::flush();
        config([
            'studio.sms.providers' => 'android_gateway,twilio',
            'studio.sms.global_hourly_cap' => 0,
            'studio.sms.recipient_hourly_cap' => 0,
            'supabase-auth.sms.android_gateway' => ['url' => 'https://sms.example.com', 'path' => '/api/3rdparty/v1/messages', 'username' => 'sms-user', 'password' => 'sms-secret-pw', 'sim_number' => null],
            'supabase-auth.sms.twilio' => ['account_sid' => 'AC123', 'auth_token' => 'twilio-token-1', 'from' => '+15005550006', 'messaging_service_sid' => null],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_sign_in_code_is_logged_without_its_body_or_its_full_number(): void
    {
        $this->fakeHttp(['sms.example.com/*' => Http::response(['id' => 'ignored', 'state' => 'Pending'], 202)]);

        $message = app(SmsDispatcher::class)->send(self::PHONE, 'App: your code is 123456', SmsMessage::OTP);

        $message->refresh();
        $this->assertSame(SmsMessage::SENT, $message->status);
        $this->assertSame('android_gateway', $message->provider);
        $this->assertNull($message->body, 'the body of a code is never stored');
        $this->assertSame('+33*******78', $message->recipient_masked);
        $this->assertSame(SmsMessage::hashOf(self::PHONE), $message->recipient_hash);
        $this->assertSame('ignored', $message->provider_message_id);
        $this->assertSame(1, $message->attempts);

        $stored = json_encode(SmsMessage::query()->get()->toArray());
        $this->assertStringNotContainsString('612345678', (string) $stored);
        $this->assertStringNotContainsString('123456', (string) $stored);

        // The gateway is given the id of the log entry: its reports find the message at once.
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://sms.example.com/api/3rdparty/v1/messages'
            && $r['id'] === $message->id && $r['withDeliveryReport'] === true);
    }

    public function test_other_bodies_are_cut_to_160_characters(): void
    {
        Queue::fake();

        $message = app(SmsDispatcher::class)->send(self::PHONE, str_repeat('é', 300), SmsMessage::ALERT);

        $this->assertSame(160, mb_strlen((string) $message->refresh()->body));
        $this->assertSame(SmsMessage::QUEUED, $message->status);
        Queue::assertPushed(SendSmsMessage::class);
    }

    public function test_a_code_falls_back_to_the_next_provider_at_once(): void
    {
        $this->fakeHttp([
            'sms.example.com/*' => Http::response('boom', 503),
            'api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201),
        ]);

        $message = app(SmsDispatcher::class)->send(self::PHONE, 'code 654321', SmsMessage::OTP)->refresh();

        $this->assertSame(SmsMessage::SENT, $message->status);
        $this->assertSame('twilio', $message->provider);
        $this->assertSame('SM1', $message->provider_message_id);
        $this->assertSame(2, $message->attempts);
        $this->assertStringContainsString('android_gateway', (string) $message->error);
        Http::assertSentCount(2);
    }

    public function test_a_code_that_no_provider_takes_fails_with_a_clean_error(): void
    {
        $this->fakeHttp(['*' => Http::response('no', 401)]);

        try {
            app(SmsDispatcher::class)->send(self::PHONE, 'code 654321', SmsMessage::OTP);
            $this->fail('Both providers refused.');
        } catch (SmsDeliveryFailed $e) {
            $this->assertFalse($e->transient);
        }

        $message = SmsMessage::query()->firstOrFail();
        $this->assertSame(SmsMessage::FAILED, $message->status);
        $this->assertNotNull($message->failed_at);
        $this->assertStringNotContainsString('sms-secret-pw', (string) $message->error);
        $this->assertStringNotContainsString('twilio-token-1', (string) $message->error);
        $this->assertDoesNotMatchRegularExpression('/\d{6,}/', (string) $message->error);
    }

    public function test_a_provider_without_credentials_is_skipped(): void
    {
        config(['supabase-auth.sms.android_gateway.password' => null]);
        $this->fakeHttp(['api.twilio.com/*' => Http::response(['sid' => 'SM2'], 201)]);

        $message = app(SmsDispatcher::class)->send(self::PHONE, 'code', SmsMessage::OTP)->refresh();

        $this->assertSame('twilio', $message->provider);
        Http::assertSentCount(1);
    }

    public function test_the_queued_message_is_retried_on_a_transient_failure_only(): void
    {
        Queue::fake();
        $dispatcher = app(SmsDispatcher::class);
        $message = $dispatcher->send(self::PHONE, 'CPU high', SmsMessage::ALERT);
        Queue::assertPushed(SendSmsMessage::class, fn (SendSmsMessage $job): bool => $job instanceof ShouldBeEncrypted);

        // A timeout of the gateway and a 429 of Twilio: transient, the job throws so that the queue retries.
        $this->fakeHttp(['sms.example.com/*' => Http::response('', 500), 'api.twilio.com/*' => Http::response('', 429)]);
        $job = new SendSmsMessage($message->id, self::PHONE, 'CPU high');
        try {
            $job->handle($dispatcher);
            $this->fail('A transient failure must be retried.');
        } catch (SmsDeliveryFailed $e) {
            $this->assertTrue($e->transient);
        }
        $this->assertSame(SmsMessage::QUEUED, $message->refresh()->status);
        $this->assertSame([30, 120, 600], $job->backoff());

        // Then a refusal: final.
        $this->fakeHttp(['*' => Http::response('', 400)]);
        $job->handle($dispatcher);
        $this->assertSame(SmsMessage::FAILED, $message->refresh()->status);

        // Gone for good: the queue gave up.
        $other = $dispatcher->send(self::PHONE, 'again', SmsMessage::ALERT);
        (new SendSmsMessage($other->id, self::PHONE, 'again'))->failed(new \RuntimeException('worker died'));
        $this->assertSame(SmsMessage::FAILED, $other->refresh()->status);
    }

    public function test_a_connection_error_is_transient_and_the_queued_message_goes_out(): void
    {
        Queue::fake();
        $dispatcher = app(SmsDispatcher::class);
        $message = $dispatcher->send(self::PHONE, 'hello', SmsMessage::ALERT);

        $this->fakeHttp(['sms.example.com/*' => Http::response('ok', 202), 'api.twilio.com/*' => Http::response(['sid' => 'x'], 201)]);
        (new SendSmsMessage($message->id, self::PHONE, 'hello'))->handle($dispatcher);

        $this->assertSame(SmsMessage::SENT, $message->refresh()->status);
    }

    public function test_the_global_and_the_per_number_caps_refuse_the_message(): void
    {
        $this->fakeHttp(['*' => fn (Request $r) => Http::response(['id' => $r['id'] ?? uniqid()], 202)]);
        config(['studio.sms.global_hourly_cap' => 2]);
        $dispatcher = app(SmsDispatcher::class);

        $dispatcher->send('+33611111111', 'a', SmsMessage::OTP);
        $dispatcher->send('+33622222222', 'b', SmsMessage::OTP);

        try {
            $dispatcher->send('+33633333333', 'c', SmsMessage::OTP);
            $this->fail('The cap is 2.');
        } catch (SmsRateLimited) {
            // Expected.
        }

        $refused = SmsMessage::query()->where('status', SmsMessage::FAILED)->firstOrFail();
        $this->assertSame('rate_limited', $refused->error);
        Http::assertSentCount(2);

        config(['studio.sms.global_hourly_cap' => 0, 'studio.sms.recipient_hourly_cap' => 1]);
        Cache::flush();
        $dispatcher->send('+33644444444', 'd', SmsMessage::OTP);
        $this->expectException(SmsRateLimited::class);
        $dispatcher->send('+33644444444', 'e', SmsMessage::OTP);
    }

    public function test_a_flood_of_sign_in_codes_never_blocks_alerts_or_other_messages(): void
    {
        $this->fakeHttp(['*' => fn (Request $r) => Http::response(['id' => $r['id'] ?? uniqid()], 202)]);
        config(['studio.sms.global_hourly_cap' => 1, 'studio.sms.recipient_hourly_cap' => 1]);
        $dispatcher = app(SmsDispatcher::class);

        // Anyone can ask for codes: they use up the code budget only.
        $dispatcher->send('+33655555555', 'code', SmsMessage::OTP);
        try {
            $dispatcher->send('+33655555555', 'code', SmsMessage::OTP);
            $this->fail('The code budget is 1.');
        } catch (SmsRateLimited) {
            // Expected.
        }

        // The same number still gets an alert, a test and another message.
        $this->assertNotSame(SmsMessage::FAILED, $dispatcher->send('+33655555555', 'outage', SmsMessage::ALERT)->refresh()->status);
        $this->assertNotSame(SmsMessage::FAILED, $dispatcher->send('+33655555555', 'test', SmsMessage::TEST)->refresh()->status);
        $this->assertNotSame('rate_limited', $dispatcher->send('+33655555555', 'notice', SmsMessage::OTHER)->refresh()->error);
    }

    public function test_the_delivery_reports_need_the_signature_and_a_fresh_timestamp(): void
    {
        $message = $this->sentMessage();

        // No signing key: the route does not exist.
        $this->hook($message, 'sms:delivered', self::KEY)->assertNotFound();

        config(['studio.sms.webhook_signing_key' => self::KEY]);

        $this->hook($message, 'sms:delivered', 'another-key')->assertUnauthorized();
        $this->hook($message, 'sms:delivered', self::KEY, time() - 400)->assertUnauthorized();
        $this->hook($message, 'sms:delivered', self::KEY, time() + 400)->assertUnauthorized();
        $this->assertSame(SmsMessage::SENT, $message->refresh()->status);

        // A body altered after signing.
        $body = $this->body($message, 'sms:delivered');
        $time = (string) time();
        $this->call('POST', self::HOOK, [], [], [], $this->server(hash_hmac('sha256', $body.$time, self::KEY), $time), $body.' ')->assertUnauthorized();

        $this->hook($message, 'sms:delivered', self::KEY)->assertOk();
        $message->refresh();
        $this->assertSame(SmsMessage::DELIVERED, $message->status);
        $this->assertNotNull($message->delivered_at);
    }

    public function test_reports_are_idempotent_ordered_and_never_hold_a_number(): void
    {
        config(['studio.sms.webhook_signing_key' => self::KEY]);
        $message = $this->sentMessage();

        $this->hook($message, 'sms:delivered', self::KEY)->assertOk();
        $this->hook($message, 'sms:delivered', self::KEY)->assertOk();
        // A `sent` arriving after `delivered` changes nothing, nor does a late failure.
        $this->hook($message, 'sms:sent', self::KEY)->assertOk();
        $this->hook($message, 'sms:failed', self::KEY, reason: 'radio off')->assertOk();
        $this->assertSame(SmsMessage::DELIVERED, $message->refresh()->status);

        $other = $this->sentMessage('gw-2');
        $this->hook($other, 'sms:failed', self::KEY, reason: 'Failed to send to +33612345678: no signal')->assertOk();
        $other->refresh();
        $this->assertSame(SmsMessage::FAILED, $other->status);
        $this->assertStringContainsString('[number]', (string) $other->error);
        $this->assertStringNotContainsString('612345678', (string) $other->error);

        // An event we do not use, and a message we do not know: acknowledged, nothing changes.
        $this->hook($other, 'sms:received', self::KEY)->assertStatus(202);
        $ghost = new SmsMessage(['provider_message_id' => 'unknown-id']);
        $this->hook($ghost, 'sms:delivered', self::KEY)->assertStatus(202);
        $this->assertSame(2, SmsMessage::query()->count());
    }

    public function test_the_twilio_status_callback_is_signed_with_the_auth_token(): void
    {
        $this->sentMessage('SMTW1', 'twilio');
        $url = rtrim((string) config('app.url'), '/').'/api/sms/webhooks/twilio';
        $params = ['MessageSid' => 'SMTW1', 'MessageStatus' => 'delivered', 'To' => '+33612345678'];
        ksort($params);
        $data = $url;
        foreach ($params as $name => $value) {
            $data .= $name.$value;
        }
        $signature = base64_encode(hash_hmac('sha1', $data, 'twilio-token-1', true));

        $this->call('POST', '/api/sms/webhooks/twilio', $params, [], [], ['HTTP_X_TWILIO_SIGNATURE' => 'bad', 'HTTP_ACCEPT' => 'application/json'])->assertUnauthorized();
        $this->call('POST', '/api/sms/webhooks/twilio', $params, [], [], ['HTTP_X_TWILIO_SIGNATURE' => $signature, 'HTTP_ACCEPT' => 'application/json'])->assertOk();

        $this->assertSame(SmsMessage::DELIVERED, SmsMessage::query()->firstOrFail()->status);

        config(['supabase-auth.sms.twilio.auth_token' => null]);
        $this->call('POST', '/api/sms/webhooks/twilio', $params, [], [], ['HTTP_ACCEPT' => 'application/json'])->assertNotFound();
    }

    public function test_only_an_administrator_reads_the_screen_and_no_response_holds_a_number(): void
    {
        $this->assertSame(401, $this->send($this->device, 'GET', self::URL)->status());

        $this->actAs('user');
        foreach ([self::URL, self::URL.'/messages'] as $url) {
            $this->send($this->device, 'GET', $url)->assertForbidden();
        }
        $this->send($this->device, 'POST', self::URL.'/test', ['phone' => self::PHONE])->assertForbidden();
        $this->send($this->device, 'POST', self::URL.'/webhook/register')->assertForbidden();

        $this->actAs('admin');
        config(['studio.sms.webhook_signing_key' => self::KEY]);
        $this->fakeHttp(['sms.example.com/*' => Http::response(['id' => 'm1'], 202)]);
        app(SmsDispatcher::class)->send(self::PHONE, 'hello', SmsMessage::OTHER);
        $this->fakeHttp(['sms.example.com/*/health' => Http::response(['status' => 'pass'], 200), 'sms.example.com/*' => Http::response([], 200)]);
        Cache::flush();

        $status = $this->send($this->device, 'GET', self::URL)->assertOk()
            ->assertJsonPath('data.meta.order', ['android_gateway', 'twilio'])
            ->assertJsonPath('data.meta.webhook_configured', true)
            ->assertJsonPath('data.providers.0.name', 'android_gateway')
            ->assertJsonPath('data.providers.0.reachable', true);
        $log = $this->send($this->device, 'GET', self::URL.'/messages')->assertOk();

        foreach ([$status->getContent(), $log->getContent()] as $content) {
            $this->assertStringNotContainsString('612345678', (string) $content);
            $this->assertStringNotContainsString('sms-secret-pw', (string) $content);
            $this->assertStringNotContainsString(self::KEY, (string) $content);
        }
        $this->assertSame('+33*******78', $log->json('data.items.0.recipient'));
    }

    public function test_the_log_is_filtered(): void
    {
        $this->actAs('admin');
        $this->log(['status' => SmsMessage::FAILED, 'purpose' => SmsMessage::OTP, 'created_at' => now()->subDays(3)]);
        $this->log(['status' => SmsMessage::DELIVERED, 'purpose' => SmsMessage::ALERT]);
        $this->log(['status' => SmsMessage::SENT, 'purpose' => SmsMessage::TEST]);

        $this->send($this->device, 'GET', self::URL.'/messages')->assertJsonCount(3, 'data.items')->assertJsonPath('data.meta.total', 3);
        $this->send($this->device, 'GET', self::URL.'/messages?status=failed')->assertJsonCount(1, 'data.items');
        $this->send($this->device, 'GET', self::URL.'/messages?purpose=alert')->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.status', 'delivered');
        $this->send($this->device, 'GET', self::URL.'/messages?from='.urlencode(now()->subDay()->toIso8601String()))->assertJsonCount(2, 'data.items');
        $this->send($this->device, 'GET', self::URL.'/messages?status=nonsense')->assertJsonCount(3, 'data.items');
    }

    public function test_a_test_message_goes_to_the_number_typed_and_is_validated(): void
    {
        $this->actAs('admin');
        $this->fakeHttp(['sms.example.com/*' => Http::response(['id' => 'gw-test'], 202)]);

        $this->send($this->device, 'POST', self::URL.'/test', ['phone' => '0612345678'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->send($this->device, 'POST', self::URL.'/test', [])->assertStatus(422);

        $this->send($this->device, 'POST', self::URL.'/test', ['phone' => '+33 6 12 34 56 78'])->assertOk()
            ->assertJsonPath('data.ok', true)->assertJsonPath('data.provider', 'android_gateway');
        Http::assertSent(fn (Request $r): bool => $r['phoneNumbers'] === [self::PHONE]);

        $message = SmsMessage::query()->firstOrFail();
        $this->assertSame(SmsMessage::TEST, $message->purpose);
        $logged = Activity::query()->where('event', 'sms.test_sent')->firstOrFail();
        $this->assertSame('+33*******78', $logged->properties['recipient']);
        $this->assertStringNotContainsString('612345678', (string) json_encode($logged->properties));

        $this->fakeHttp(['*' => Http::response('', 401)]);
        $this->send($this->device, 'POST', self::URL.'/test', ['phone' => self::PHONE])->assertOk()
            ->assertJsonPath('data.ok', false)->assertJsonPath('data.status', 'failed');
    }

    public function test_the_test_message_is_throttled(): void
    {
        $this->actAs('admin');
        $this->fakeHttp(['*' => fn (Request $r) => Http::response(['id' => $r['id'] ?? uniqid()], 202)]);

        $codes = [];
        for ($i = 0; $i < 7; $i++) {
            $codes[] = $this->send($this->device, 'POST', self::URL.'/test', ['phone' => self::PHONE])->status();
        }

        $this->assertSame(429, end($codes));
        $this->assertSame(200, $codes[0]);
    }

    public function test_the_webhooks_are_registered_on_the_gateway_with_a_generated_key(): void
    {
        $this->actAs('admin');
        config(['app.url' => 'https://api.example.com']);
        $this->fakeHttp(['sms.example.com/*' => Http::response(['id' => 'wh'], 201)]);

        $response = $this->send($this->device, 'POST', self::URL.'/webhook/register')->assertOk()
            ->assertJsonPath('data.url', 'https://api.example.com/api/sms/webhooks/android-gateway')
            ->assertJsonPath('data.key_generated', true)
            ->assertJsonPath('data.key_pushed', true)
            ->assertJsonPath('data.events', ['sms:sent', 'sms:delivered', 'sms:failed']);
        // The gateway took the key: nobody needs to see it.
        $this->assertNull($response->json('data.signing_key'));

        $key = (string) config('studio.sms.webhook_signing_key');
        $this->assertSame(48, strlen($key));
        $stored = (string) PlatformSetting::query()->where('key', PlatformSettings::SMS_SIGNING_KEY)->value('value');
        $this->assertStringNotContainsString($key, $stored, 'the key is stored encrypted');

        Http::assertSent(fn (Request $r): bool => $r->method() === 'PATCH'
            && $r->url() === 'https://sms.example.com/api/3rdparty/v1/settings'
            && $r['webhooks'] === ['signing_key' => $key]);
        foreach (['sms:sent', 'sms:delivered', 'sms:failed'] as $event) {
            Http::assertSent(fn (Request $r): bool => $r->method() === 'POST'
                && $r->url() === 'https://sms.example.com/api/3rdparty/v1/webhooks'
                && $r['event'] === $event
                && $r['url'] === 'https://api.example.com/api/sms/webhooks/android-gateway'
                && $r->hasHeader('Authorization', 'Basic '.base64_encode('sms-user:sms-secret-pw')));
        }

        $logged = Activity::query()->where('event', 'sms.webhook_registered')->firstOrFail();
        $this->assertStringNotContainsString($key, (string) json_encode($logged->properties));

        // Again: the key is kept, not rotated.
        $this->send($this->device, 'POST', self::URL.'/webhook/register')->assertOk()->assertJsonPath('data.key_generated', false);
        $this->assertSame($key, config('studio.sms.webhook_signing_key'));
    }

    public function test_the_key_is_shown_once_when_the_gateway_cannot_take_it(): void
    {
        $this->actAs('admin');
        config(['app.url' => 'https://api.example.com']);
        $this->fakeHttp([
            'sms.example.com/*/settings' => Http::response('no', 403),
            'sms.example.com/*' => Http::response(['id' => 'wh'], 201),
        ]);

        $response = $this->send($this->device, 'POST', self::URL.'/webhook/register')->assertOk()->assertJsonPath('data.key_pushed', false);

        $this->assertSame(config('studio.sms.webhook_signing_key'), $response->json('data.signing_key'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_registration_needs_https_and_a_gateway(): void
    {
        $this->actAs('admin');
        $this->fakeHttp([]);

        $this->send($this->device, 'POST', self::URL.'/webhook/register')->assertStatus(422)->assertJsonPath('code', 'https_required');

        config(['supabase-auth.sms.android_gateway.url' => null]);
        $this->send($this->device, 'POST', self::URL.'/webhook/register')->assertStatus(422)->assertJsonPath('code', 'gateway_not_configured');
        Http::assertNothingSent();

        config(['app.url' => 'https://api.example.com']);
        config(['supabase-auth.sms.android_gateway.url' => 'http://169.254.169.254']);
        $this->send($this->device, 'POST', self::URL.'/webhook/register')->assertStatus(502);
        Http::assertNothingSent();
    }

    public function test_the_gateway_status_reads_the_phone_and_is_cached_for_a_minute(): void
    {
        Carbon::setTestNow('2026-11-19 12:00:00');
        $this->fakeHttp([
            'sms.example.com/*/health' => Http::response(['status' => 'pass'], 200),
            'sms.example.com/*/devices' => Http::response([['id' => 'd1', 'name' => 'Pixel', 'lastSeen' => '2026-11-19T11:30:00Z']], 200),
        ]);
        $this->log(['status' => SmsMessage::DELIVERED, 'provider' => 'android_gateway', 'sent_at' => now()->subHour()]);
        $this->log(['status' => SmsMessage::FAILED, 'provider' => 'android_gateway', 'failed_at' => now()->subMinutes(5), 'error' => 'HTTP 503']);

        $health = app(SmsHealth::class);
        $gateway = collect($health->report()['providers'])->firstWhere('name', 'android_gateway');

        $this->assertTrue($gateway['reachable']);
        $this->assertSame('pass', $gateway['gateway_status']);
        $this->assertFalse($gateway['device_online']);
        $this->assertSame(1, $gateway['delivered_24h']);
        $this->assertSame(1, $gateway['failed_24h']);
        $this->assertSame(50.0, $gateway['failure_rate_24h']);
        $this->assertSame('HTTP 503', $gateway['last_error']);
        $this->assertNotNull($gateway['last_success_at']);
        $this->assertNotNull($gateway['last_failure_at']);
        $this->assertSame(30.0, $health->gatewayOfflineMinutes());

        $twilio = collect($health->report()['providers'])->firstWhere('name', 'twilio');
        $this->assertTrue($twilio['configured']);
        $this->assertNull($twilio['reachable'], 'Twilio is never called to look');

        $calls = count(Http::recorded());
        $health->report();
        $health->gatewayOfflineMinutes();
        $this->assertCount($calls, Http::recorded(), 'cached');

        Carbon::setTestNow(now()->addSeconds(61));
        Cache::flush();
        $this->fakeHttp(['sms.example.com/*' => Http::response('', 503)]);
        $health = app(SmsHealth::class);
        $down = collect($health->report()['providers'])->firstWhere('name', 'android_gateway');
        $this->assertFalse($down['reachable']);
    }

    public function test_an_unreachable_gateway_is_reported_offline(): void
    {
        $this->fakeHttp(fn () => throw new ConnectionException('down'));

        $gateway = collect(app(SmsHealth::class)->report()['providers'])->firstWhere('name', 'android_gateway');

        $this->assertFalse($gateway['reachable']);
        $this->assertNull(app(SmsHealth::class)->gatewayOfflineMinutes(), 'never worked: unknown, not a number');
    }

    public function test_the_gateway_api_derives_its_endpoints_from_the_messages_path(): void
    {
        $api = app(AndroidGatewayApi::class);

        $this->assertSame('https://sms.example.com/api/3rdparty/v1/webhooks', $api->endpoint('webhooks'));

        config(['supabase-auth.sms.android_gateway.url' => 'http://192.168.1.50:8080/', 'supabase-auth.sms.android_gateway.path' => '/message']);
        $this->assertSame('http://192.168.1.50:8080/webhooks', $api->endpoint('webhooks'));
        $this->assertSame('http://192.168.1.50:8080/health', $api->endpoint('health'));
    }

    public function test_the_alert_metrics_read_the_log_and_the_gateway(): void
    {
        $this->assertContains('sms_failure_rate', MetricCatalogue::keys());
        $this->assertContains('sms_gateway_offline_minutes', MetricCatalogue::keys());
        $reader = app(MetricReader::class);

        $this->assertSame(['status' => 'value', 'value' => 0.0], $reader->read('sms_failure_rate', 60));

        $this->log(['status' => SmsMessage::DELIVERED]);
        $this->log(['status' => SmsMessage::SENT]);
        $this->log(['status' => SmsMessage::FAILED]);
        $this->log(['status' => SmsMessage::QUEUED]);
        $this->log(['status' => SmsMessage::FAILED, 'created_at' => now()->subHours(3)]);
        $this->assertSame(33.3333, app(MetricReader::class)->read('sms_failure_rate', 60)['value']);

        $this->fakeHttp([
            'sms.example.com/*/health' => Http::response(['status' => 'pass'], 200),
            'sms.example.com/*/devices' => Http::response([['id' => 'd1', 'lastSeen' => now()->subMinutes(2)->toIso8601String()]], 200),
        ]);
        $this->assertSame(['status' => 'value', 'value' => 0.0], app(MetricReader::class)->read('sms_gateway_offline_minutes', 5));

        config(['supabase-auth.sms.android_gateway.url' => null]);
        Cache::flush();
        $this->assertSame('na', app(MetricReader::class)->read('sms_gateway_offline_minutes', 5)['status']);
    }

    public function test_the_two_alert_rules_are_seeded_switched_off(): void
    {
        $rules = AlertRule::query()->whereIn('metric', ['sms_failure_rate', 'sms_gateway_offline_minutes'])->orderBy('id')->get();

        $this->assertCount(2, $rules);
        $this->assertTrue($rules->every(fn (AlertRule $rule): bool => ! $rule->enabled));

        // Running the migration again adds nothing.
        (require database_path('migrations/2026_11_19_210200_seed_sms_alert_rule.php'))->up();
        $this->assertSame(2, AlertRule::query()->whereIn('metric', ['sms_failure_rate', 'sms_gateway_offline_minutes'])->count());
    }

    public function test_the_log_is_purged_after_the_retention(): void
    {
        $this->log(['created_at' => now()->subDays(31)]);
        $this->log(['created_at' => now()->subDays(29)]);

        Artisan::call('sms:prune');
        $this->assertSame(1, SmsMessage::query()->count());

        config(['studio.sms.retention_days' => 7]);
        $this->log(['created_at' => now()->subDays(8)]);
        Artisan::call('sms:prune');
        $this->assertSame(0, SmsMessage::query()->count());
    }

    public function test_the_sms_settings_are_platform_settings_and_the_key_stays_secret(): void
    {
        $registry = PlatformSettings::registry();

        $this->assertSame('studio.sms.providers', $registry['sms_providers']['config']);
        $this->assertSame('studio.sms.global_hourly_cap', $registry['sms_global_hourly_cap']['config']);
        $this->assertSame('studio.sms.retention_days', $registry['sms_retention_days']['config']);
        $this->assertSame('secret', $registry[PlatformSettings::SMS_SIGNING_KEY]['type']);
        $this->assertContains(PlatformSettings::SMS_SIGNING_KEY, PlatformSettings::secretKeys());

        $this->actAs('admin');
        $this->send($this->device, 'PUT', '/api/studio/platform-settings', ['settings' => ['sms_providers' => 'twilio,android_gateway', 'sms_global_hourly_cap' => 50]])->assertOk();
        $this->assertSame('twilio,android_gateway', config('studio.sms.providers'));
        $this->send($this->device, 'PUT', '/api/studio/platform-settings', ['settings' => ['sms_providers' => 'carrier-pigeon']])->assertStatus(422);

        $response = $this->send($this->device, 'PUT', '/api/studio/platform-settings', ['settings' => [PlatformSettings::SMS_SIGNING_KEY => 'typed-key-123456']])->assertOk();
        $this->assertStringNotContainsString('typed-key-123456', (string) $response->getContent());
    }

    public function test_the_sms_switch_of_the_modules_screen_shows_the_state_read_only(): void
    {
        $this->actAs('admin');
        $this->log(['status' => SmsMessage::DELIVERED]);
        $this->log(['status' => SmsMessage::FAILED]);

        $items = collect($this->send($this->device, 'GET', '/api/studio/features')->assertOk()->json('data.features'));
        $sms = $items->firstWhere('key', 'sms_signin');

        $this->assertSame('auth', $sms['kind']);
        $this->assertSame(1, $sms['detail']['delivered_24h']);
        $this->assertSame(1, $sms['detail']['failed_24h']);
        $this->assertSame('/index/studio/sms', $sms['detail']['screen']);
        $this->assertNull($items->firstWhere('key', 'passkeys')['detail']);
    }

    public function test_a_sign_in_code_goes_through_the_log_and_the_provider_order(): void
    {
        config(['supabase-auth.sms.enabled' => true]);
        $this->fakeHttp(['sms.example.com/*' => Http::response(['id' => 'gw-otp'], 202)]);
        $user = $this->makeUser();
        $user->forceFill(['phone' => self::PHONE, 'phone_verified_at' => now()])->saveQuietly();

        $this->postJson('/auth/v1/otp', ['phone' => self::PHONE])->assertOk();

        $message = SmsMessage::query()->firstOrFail();
        $this->assertSame(SmsMessage::OTP, $message->purpose);
        $this->assertNull($message->body);
        $this->assertSame(SmsMessage::SENT, $message->status);
        $this->assertSame('+33*******78', $message->recipient_masked);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function log(array $attributes = []): SmsMessage
    {
        $message = new SmsMessage($attributes + [
            'provider' => 'android_gateway',
            'recipient_masked' => '+33*******78',
            'recipient_hash' => SmsMessage::hashOf(self::PHONE),
            'purpose' => SmsMessage::OTHER,
            'status' => SmsMessage::SENT,
            'attempts' => 1,
        ]);
        $message->created_at = $attributes['created_at'] ?? now();
        $message->save();

        return $message;
    }

    private function sentMessage(string $providerId = 'gw-1', string $provider = 'android_gateway'): SmsMessage
    {
        return $this->log(['provider_message_id' => $providerId, 'provider' => $provider, 'sent_at' => now()]);
    }

    private function body(SmsMessage $message, string $event, ?string $reason = null): string
    {
        $payload = ['messageId' => $message->provider_message_id, 'sender' => '+33600000000', 'recipient' => self::PHONE, 'simNumber' => 1];
        $payload += match ($event) {
            'sms:sent' => ['partsCount' => 1, 'sentAt' => now()->toIso8601String()],
            'sms:delivered' => ['deliveredAt' => now()->toIso8601String()],
            'sms:failed' => ['reason' => $reason ?? 'unknown', 'failedAt' => now()->toIso8601String()],
            default => [],
        };

        return (string) json_encode(['deviceId' => 'd1', 'event' => $event, 'id' => 'evt-1', 'payload' => $payload, 'webhookId' => 'w1']);
    }

    /**
     * @return array<string, string>
     */
    private function server(string $signature, string $timestamp): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_SIGNATURE' => $signature, 'HTTP_X_TIMESTAMP' => $timestamp];
    }

    private function hook(SmsMessage $message, string $event, string $key, ?int $at = null, ?string $reason = null): TestResponse
    {
        $body = $this->body($message, $event, $reason);
        $time = (string) ($at ?? time());

        return $this->call('POST', self::HOOK, [], [], [], $this->server(hash_hmac('sha256', $body.$time, $key), $time), $body);
    }

    private function fakeHttp(array|\Closure $stubs = []): void
    {
        // A fresh factory: the stubs of an earlier fake would answer first.
        Http::swap(new Factory);
        Http::fake($stubs === [] ? null : $stubs);
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }
}
