<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Events\PaymentStatusChanged;
use App\Models\AlertRule;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Payments\PaymentMoney;
use App\Services\Payments\PaymentReconciler;
use App\Services\Payments\PaymentScrubber;
use App\Services\Payments\PaymentService;
use App\Services\Payments\StatusResult;
use App\Services\Studio\Alerts\MetricCatalogue;
use App\Services\Studio\Alerts\MetricReader;
use App\Services\Studio\PlatformFeatures;
use App\Services\Studio\PlatformSettings;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SupabaseLaravel\Rls\Facades\Rls;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Mobile money payments: the three providers (Http::fake, no real call), the
 * idempotency, the webhooks and their verification, the state machine, the
 * reconciliation, the row policies, the brick and Studio > Paiements.
 */
class PaymentsTest extends AuthTestCase
{
    private const WAVE_SECRET = 'whsec-test-secret';

    private const PHONE = '+2250700000042';

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'app.url' => 'https://api.example.com',
            'payments.return_url' => 'https://app.example.com/pay',
            'payments.enabled_providers' => 'wave,orange_money,mtn_momo',
            'payments.ttl_minutes' => 30,
            'payments.create_per_hour' => 1000,
            'payments.wave' => ['mode' => 'test', 'api_key' => 'wave_sn_test_key', 'webhook_secret' => self::WAVE_SECRET, 'min_amount' => 100, 'max_amount' => 1000000],
            'payments.orange_money' => ['mode' => 'test', 'client_id' => 'orange-id', 'client_secret' => 'orange-secret', 'merchant_key' => 'merchant-key-1', 'country' => 'ci', 'min_amount' => 100, 'max_amount' => 1000000],
            'payments.mtn_momo' => ['mode' => 'test', 'subscription_key' => 'sub-key-1', 'api_user' => 'api-user-1234', 'api_key' => 'mtn-api-key', 'target_environment' => 'mtnivorycoast', 'min_amount' => 1, 'max_amount' => 1000000],
        ]);
        app(PlatformFeatures::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- Create, per provider --------------------------------------------------

    public function test_wave_creates_a_checkout_session(): void
    {
        $this->fakeHttp(['api.wave.com/v1/checkout/sessions' => Http::response(['id' => 'cos-123', 'wave_launch_url' => 'https://pay.wave.com/c/cos-123', 'checkout_status' => 'open', 'payment_status' => 'processing'], 200)]);
        $this->actAs('user');

        $response = $this->pay(['provider' => 'wave'], 'key-wave-0001')->assertCreated();

        $response->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.amount', 5000)
            ->assertJsonPath('data.currency', 'XOF')
            ->assertJsonPath('data.next_action.type', 'redirect')
            ->assertJsonPath('data.next_action.url', 'https://pay.wave.com/c/cos-123');

        $payment = Payment::query()->firstOrFail();
        $this->assertSame('cos-123', $payment->provider_reference);

        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://api.wave.com/v1/checkout/sessions'
            && $r->hasHeader('Authorization', 'Bearer wave_sn_test_key')
            && $r['amount'] === '5000' && $r['currency'] === 'XOF'
            && $r['client_reference'] === $payment->reference
            && str_starts_with((string) $r['success_url'], 'https://app.example.com/pay'));
    }

    public function test_orange_money_creates_a_web_payment_and_keeps_its_tokens_encrypted(): void
    {
        $this->fakeHttp([
            'api.orange.com/oauth/v3/token' => Http::response(['access_token' => 'orange-bearer', 'expires_in' => 7776000], 200),
            'api.orange.com/orange-money-webpay/*' => Http::response(['status' => 201, 'message' => 'OK', 'pay_token' => 'PAYTOKEN-SECRET-1', 'payment_url' => 'https://webpayment-sb.orange-money.com/pay/PAYTOKEN-SECRET-1', 'notif_token' => 'NOTIFTOKEN-SECRET-1'], 201),
        ]);
        $this->actAs('user');

        $response = $this->pay(['provider' => 'orange_money', 'amount' => 2500], 'key-orange-001')->assertCreated();

        $response->assertJsonPath('data.next_action.url', 'https://webpayment-sb.orange-money.com/pay/PAYTOKEN-SECRET-1');
        $this->assertStringNotContainsString('NOTIFTOKEN-SECRET-1', $response->getContent());

        $payment = Payment::query()->firstOrFail();
        $this->assertSame('NOTIFTOKEN-SECRET-1', $payment->provider_data['notif_token']);
        $raw = (string) DB::table('payments')->value('provider_data');
        $this->assertStringNotContainsString('NOTIFTOKEN', $raw);
        $this->assertStringNotContainsString('PAYTOKEN', $raw);

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/orange-money-webpay/dev/v1/webpayment')
            && $r->hasHeader('Authorization', 'Bearer orange-bearer')
            && $r['currency'] === 'OUV' && $r['amount'] === 2500 && $r['merchant_key'] === 'merchant-key-1'
            && $r['order_id'] === $payment->reference
            && $r['notif_url'] === 'https://api.example.com/api/payments/webhooks/orange_money?payment='.$payment->id);
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/oauth/v3/token') && $r->hasHeader('Authorization', 'Basic '.base64_encode('orange-id:orange-secret')));
    }

    public function test_mtn_momo_requests_to_pay_with_our_reference_and_masks_the_number(): void
    {
        $this->fakeHttp([
            'sandbox.momodeveloper.mtn.com/collection/token/' => Http::response(['access_token' => 'mtn-bearer', 'expires_in' => 3600], 200),
            'sandbox.momodeveloper.mtn.com/collection/v1_0/requesttopay' => Http::response('', 202),
        ]);
        $this->actAs('user');

        $this->pay(['provider' => 'mtn_momo', 'currency' => 'XOF'], 'key-mtn-00001')->assertStatus(422)->assertJsonValidationErrors('phone');

        $response = $this->pay(['provider' => 'mtn_momo', 'currency' => 'XOF', 'phone' => self::PHONE], 'key-mtn-00002')->assertCreated();

        $response->assertJsonPath('data.next_action.type', 'approve_on_phone')->assertJsonPath('data.phone', '+22*********42');
        $payment = Payment::query()->firstOrFail();
        $this->assertSame($payment->id, $payment->provider_reference);
        $this->assertTrue(Str::isUuid($payment->id) && $payment->id[14] === '4', 'a version 4 uuid');
        $this->assertStringNotContainsString('0700000042', (string) json_encode(DB::table('payments')->get()));

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/collection/v1_0/requesttopay')
            && $r->hasHeader('X-Reference-Id', $payment->id)
            && $r->hasHeader('X-Target-Environment', 'sandbox')
            && $r->hasHeader('Ocp-Apim-Subscription-Key', 'sub-key-1')
            && $r->hasHeader('Authorization', 'Bearer mtn-bearer')
            && $r->hasHeader('X-Callback-Url', 'https://api.example.com/api/payments/webhooks/mtn_momo')
            && $r['currency'] === 'EUR' && $r['amount'] === '5000' && $r['externalId'] === $payment->reference
            && $r['payer']['partyId'] === '2250700000042');
    }

    public function test_a_refusal_of_the_provider_fails_the_payment_and_an_unknown_outcome_leaves_it_pending(): void
    {
        $this->actAs('user');

        $this->fakeHttp(['api.wave.com/*' => Http::response(['code' => 'request-validation-error', 'message' => 'Bad amount for 22507000042'], 400)]);
        $response = $this->pay(['provider' => 'wave'], 'key-refused-001')->assertCreated();
        $response->assertJsonPath('data.status', 'failed');
        $this->assertStringNotContainsString('22507000042', (string) $response->json('data.failure_reason'));

        $this->fakeHttp(['api.wave.com/*' => Http::response('boom', 503)]);
        $this->pay(['provider' => 'wave'], 'key-unknown-001')->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.next_action', null);
    }

    public function test_amounts_currencies_and_providers_are_checked(): void
    {
        $this->fakeHttp(['*' => Http::response([], 500)]);
        $this->actAs('user');

        $this->pay(['amount' => 50], 'key-low-000001')->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->pay(['amount' => 1000001], 'key-high-00001')->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->pay(['currency' => 'GHS'], 'key-cur-000001')->assertStatus(422)->assertJsonValidationErrors('currency');
        $this->pay(['amount' => 12.5], 'key-float-0001')->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->pay(['provider' => 'paypal'], 'key-prov-00001')->assertStatus(422)->assertJsonValidationErrors('provider');

        config(['payments.enabled_providers' => 'orange_money']);
        $this->pay(['provider' => 'wave'], 'key-off-000001')->assertStatus(422)->assertJsonValidationErrors('provider');

        config(['payments.enabled_providers' => 'wave', 'payments.wave.api_key' => '']);
        $this->pay(['provider' => 'wave'], 'key-conf-00001')->assertStatus(422)->assertJsonValidationErrors('provider');

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame('12.50', PaymentMoney::toMajorString(1250, 'GHS'));
        $this->assertSame('5000', PaymentMoney::toMajorString(5000, 'XOF'));
        $this->assertSame(1250, PaymentMoney::toMinor('12.5', 'GHS'));
        $this->assertNull(PaymentMoney::toMinor('1e3', 'XOF'));
    }

    // ---- Idempotency -------------------------------------------------------------

    public function test_the_same_key_and_body_return_the_same_payment_and_another_body_conflicts(): void
    {
        $this->fakeHttp(['api.wave.com/*' => Http::response(['id' => 'cos-1', 'wave_launch_url' => 'https://pay.wave.com/c/cos-1'], 200)]);
        $this->actAs('user');

        $first = $this->pay(['metadata' => ['b' => 2, 'a' => 1]], 'key-idem-00001')->assertCreated();
        $replay = $this->pay(['metadata' => ['a' => 1, 'b' => 2]], 'key-idem-00001')->assertOk();

        $this->assertSame($first->json('data.id'), $replay->json('data.id'));
        $replay->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(1, Payment::query()->count());
        Http::assertSentCount(1);

        $this->pay(['amount' => 6000, 'metadata' => ['a' => 1, 'b' => 2]], 'key-idem-00001')->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_the_key_is_required_and_bounded_and_unique_in_the_database(): void
    {
        $this->actAs('user');

        $this->send($this->device, 'POST', '/api/payments', $this->body())->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->pay([], 'short')->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->pay([], str_repeat('a', 129))->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        $this->pay([], 'bad key with spaces')->assertStatus(422)->assertJsonValidationErrors('idempotency_key');

        $user = $this->makeUser();
        $this->insertPayment($user, ['idempotency_key' => 'same-key-0001']);
        $this->insertPayment($this->makeUser(), ['idempotency_key' => 'same-key-0001']);

        $this->expectException(QueryException::class);
        $this->insertPayment($user, ['idempotency_key' => 'same-key-0001']);
    }

    public function test_the_metadata_is_size_and_shape_limited(): void
    {
        $this->actAs('user');

        $this->pay(['metadata' => ['blob' => str_repeat('x', 3000)]], 'key-meta-00001')->assertStatus(422)->assertJsonValidationErrors('metadata');
        $this->pay(['metadata' => [1, 2, 3]], 'key-meta-00002')->assertStatus(422)->assertJsonValidationErrors('metadata');
        $this->pay(['metadata' => ['a' => ['b' => ['c' => ['d' => 1]]]]], 'key-meta-00003')->assertStatus(422)->assertJsonValidationErrors('metadata');
    }

    // ---- Webhooks ------------------------------------------------------------------

    public function test_a_signed_wave_webhook_confirms_the_payment_once(): void
    {
        $user = $this->makeUser();
        $payment = $this->insertPayment($user);
        Event::fake([PaymentStatusChanged::class]);

        $body = $this->waveBody($payment, 'EVT-1');
        $this->wave($body)->assertOk();
        $this->wave($body)->assertOk();

        $payment->refresh();
        $this->assertSame(Payment::SUCCEEDED, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame(1, PaymentEvent::query()->where('payment_id', $payment->id)->where('external_id', 'EVT-1')->count(), 'the replay of an event is ignored');
        $event = PaymentEvent::query()->where('external_id', 'EVT-1')->firstOrFail();
        $this->assertSame(['pending', 'succeeded', 'valid'], [$event->from_status, $event->to_status, $event->signature]);

        Event::assertDispatchedTimes(PaymentStatusChanged::class, 1);
        Event::assertDispatched(PaymentStatusChanged::class, function (PaymentStatusChanged $e) use ($user, $payment): bool {
            return $e->paymentId === $payment->id && $e->status === 'succeeded' && $e->previousStatus === 'pending'
                && (string) $e->broadcastOn()[0] === 'private-user.'.$user->id
                && $e->broadcastAs() === 'payment.updated'
                && ! str_contains((string) json_encode($e->broadcastWith()), 'phone');
        });
    }

    public function test_a_wave_webhook_with_a_bad_stale_or_missing_signature_is_refused_and_logged(): void
    {
        $payment = $this->insertPayment($this->makeUser());
        $body = $this->waveBody($payment, 'EVT-3');

        $this->wave($body, signature: 'deadbeef')->assertStatus(401);
        $this->wave($body, at: time() - 3600)->assertStatus(401);
        $this->wave($body, header: false)->assertStatus(401);

        $this->assertSame(Payment::PENDING, $payment->refresh()->status);
        $this->assertSame(['invalid', 'stale', 'missing'], PaymentEvent::query()->orderBy('id')->pluck('signature')->all());
    }

    public function test_a_final_state_is_never_overwritten_by_a_late_event(): void
    {
        $payment = $this->insertPayment($this->makeUser());

        $this->wave($this->waveBody($payment, 'EVT-10'))->assertOk();
        $this->wave($this->waveBody($payment, 'EVT-11', status: 'cancelled'))->assertOk();

        $payment->refresh();
        $this->assertSame(Payment::SUCCEEDED, $payment->status);
        $this->assertSame('ignored_succeeded_to_cancelled', PaymentEvent::query()->where('external_id', 'EVT-11')->value('note'));

        $failed = $this->insertPayment($this->makeUser(), ['status' => Payment::FAILED]);
        $this->wave($this->waveBody($failed, 'EVT-12'))->assertOk();
        $this->assertSame(Payment::FAILED, $failed->refresh()->status);

        $this->assertFalse(PaymentService::canMove(Payment::CANCELLED, Payment::SUCCEEDED));
        $this->assertFalse(PaymentService::canMove(Payment::REFUNDED, Payment::SUCCEEDED));
        $this->assertTrue(PaymentService::canMove(Payment::EXPIRED, Payment::SUCCEEDED), 'the one exception: our own timeout lost against the provider');
    }

    public function test_a_success_for_another_amount_is_not_applied(): void
    {
        $payment = $this->insertPayment($this->makeUser());

        $this->wave($this->waveBody($payment, 'EVT-20', amount: '10'))->assertOk();

        $this->assertSame(Payment::PENDING, $payment->refresh()->status);
        $this->assertSame('amount_mismatch', PaymentEvent::query()->where('external_id', 'EVT-20')->value('note'));
    }

    public function test_a_wave_payment_failed_event_keeps_the_session_open(): void
    {
        $payment = $this->insertPayment($this->makeUser());
        $body = (string) json_encode(['id' => 'EVT-30', 'type' => 'checkout.session.payment_failed', 'data' => ['id' => $payment->provider_reference, 'client_reference' => $payment->reference, 'payment_status' => 'processing', 'checkout_status' => 'open', 'last_payment_error' => ['code' => 'insufficient-funds', 'message' => 'Not enough funds']]]);

        $this->wave($body)->assertOk();

        $this->assertSame(Payment::PENDING, $payment->refresh()->status);
    }

    public function test_orange_money_notification_needs_the_notif_token_of_the_creation(): void
    {
        $payment = $this->insertPayment($this->makeUser(), ['provider' => 'orange_money', 'provider_data' => ['pay_token' => 'pt-1', 'notif_token' => 'right-notif-token']]);
        $url = '/api/payments/webhooks/orange_money?payment=';

        $this->postJson($url.$payment->id, ['status' => 'SUCCESS', 'notif_token' => 'wrong'])->assertStatus(401);
        $this->postJson($url.$payment->id, ['status' => 'SUCCESS'])->assertStatus(401);
        $this->postJson($url.Str::uuid(), ['status' => 'SUCCESS', 'notif_token' => 'right-notif-token'])->assertStatus(401);
        $this->assertSame(Payment::PENDING, $payment->refresh()->status);

        $this->postJson($url.$payment->id, ['status' => 'SUCCESS', 'notif_token' => 'right-notif-token', 'txnid' => 'MP123'])->assertOk();
        $this->assertSame(Payment::SUCCEEDED, $payment->refresh()->status);

        $this->postJson($url.$payment->id, ['status' => 'FAILED', 'notif_token' => 'right-notif-token'])->assertOk();
        $this->assertSame(Payment::SUCCEEDED, $payment->refresh()->status);
    }

    public function test_an_mtn_callback_is_only_a_hint_confirmed_by_the_status_query(): void
    {
        $payment = $this->insertPayment($this->makeUser(), ['provider' => 'mtn_momo', 'provider_reference' => null]);
        $payment->forceFill(['provider_reference' => $payment->id])->save();
        $callback = ['externalId' => $payment->reference, 'status' => 'SUCCESSFUL', 'financialTransactionId' => '99'];

        $this->fakeHttp([
            'sandbox.momodeveloper.mtn.com/collection/token/' => Http::response(['access_token' => 'mtn-bearer', 'expires_in' => 3600], 200),
            'sandbox.momodeveloper.mtn.com/collection/v1_0/requesttopay/*' => Http::sequence()
                ->push(['status' => 'PENDING'], 200)
                ->push(['status' => 'SUCCESSFUL'], 200),
        ]);

        $this->putJson('/api/payments/webhooks/mtn_momo', $callback)->assertOk();
        $this->assertSame(Payment::PENDING, $payment->refresh()->status, 'a forged callback changes nothing');

        $this->postJson('/api/payments/webhooks/mtn_momo', $callback)->assertOk();
        $this->assertSame(Payment::SUCCEEDED, $payment->refresh()->status);

        Http::assertSent(fn (Request $r): bool => $r->method() === 'GET' && str_ends_with($r->url(), '/collection/v1_0/requesttopay/'.$payment->id));
        $this->assertSame('none', PaymentEvent::query()->where('payment_id', $payment->id)->where('type', 'webhook')->latest('id')->value('signature'));
    }

    public function test_an_event_about_no_known_payment_is_acknowledged_and_logged(): void
    {
        $this->postJson('/api/payments/webhooks/mtn_momo', ['externalId' => 'PNOPE', 'status' => 'SUCCESSFUL'])->assertStatus(202);
        $this->postJson('/api/payments/webhooks/nope', [])->assertNotFound();

        $this->assertSame('unknown_payment', PaymentEvent::query()->value('note'));
    }

    // ---- Reconciliation and expiry --------------------------------------------------

    public function test_the_reconciliation_asks_the_provider_about_old_pending_payments(): void
    {
        $user = $this->makeUser();
        $old = $this->insertPayment($user, ['created_at' => now()->subMinutes(5), 'provider_reference' => 'cos-old']);
        $young = $this->insertPayment($user, ['created_at' => now()->subMinute(), 'provider_reference' => 'cos-young']);

        $this->fakeHttp(['api.wave.com/v1/checkout/sessions/cos-old' => Http::response(['id' => 'cos-old', 'payment_status' => 'succeeded', 'checkout_status' => 'complete', 'amount' => '5000', 'currency' => 'XOF'], 200)]);

        $this->assertSame(0, Artisan::call('payments:reconcile'));

        $this->assertSame(Payment::SUCCEEDED, $old->refresh()->status);
        $this->assertSame(Payment::PENDING, $young->refresh()->status);
        Http::assertSentCount(1);
        $this->assertSame('poll', PaymentEvent::query()->where('payment_id', $old->id)->where('to_status', 'succeeded')->value('type'));
    }

    public function test_a_payment_past_the_ttl_that_the_provider_does_not_confirm_expires(): void
    {
        $user = $this->makeUser();
        $stale = $this->insertPayment($user, ['created_at' => now()->subMinutes(45), 'provider_reference' => 'cos-stale']);
        $this->fakeHttp(['api.wave.com/*' => Http::response(['id' => 'cos-stale', 'payment_status' => 'processing', 'checkout_status' => 'open'], 200)]);

        Artisan::call('payments:reconcile');

        $this->assertSame(Payment::EXPIRED, $stale->refresh()->status);

        // The provider is the judge: a late confirmed success still lands on an expired payment.
        $this->wave($this->waveBody($stale, 'EVT-40'))->assertOk();
        $this->assertSame(Payment::SUCCEEDED, $stale->refresh()->status);

        // The provider that cannot be reached does not expire a payment straight away.
        $other = $this->insertPayment($user, ['created_at' => now()->subMinutes(45), 'provider_reference' => 'cos-down']);
        $this->fakeHttp(['api.wave.com/*' => Http::response('down', 503)]);
        Artisan::call('payments:reconcile');
        $this->assertSame(Payment::PENDING, $other->refresh()->status);

        $this->insertPayment($user, ['created_at' => now()->subMinutes(70), 'provider_reference' => 'cos-down2']);
        Artisan::call('payments:reconcile');
        $this->assertSame(Payment::EXPIRED, Payment::query()->where('provider_reference', 'cos-down2')->value('status'));
    }

    public function test_the_reconciliation_skips_while_the_brick_is_off(): void
    {
        $payment = $this->insertPayment($this->makeUser(), ['created_at' => now()->subMinutes(45)]);
        $this->fakeHttp();
        $this->setBrick('off');

        Artisan::call('payments:reconcile');

        $this->assertSame(Payment::PENDING, $payment->refresh()->status);
        Http::assertNothingSent();
    }

    // ---- Access -----------------------------------------------------------------------

    public function test_a_user_reads_only_their_payments(): void
    {
        $me = $this->actAs('user');
        $other = $this->makeUser();
        $mine = $this->insertPayment($me);
        $theirs = $this->insertPayment($other);

        $this->send($this->device, 'GET', '/api/payments/'.$mine->id)->assertOk()->assertJsonPath('data.id', $mine->id);
        $this->send($this->device, 'GET', '/api/payments/'.$theirs->id)->assertNotFound();
        $this->send($this->device, 'GET', '/api/payments/not-a-uuid')->assertNotFound();
        $this->send($this->device, 'POST', '/api/payments/'.$theirs->id.'/refresh')->assertNotFound();
        $list = $this->send($this->device, 'GET', '/api/payments')->assertOk();
        $this->assertSame([$mine->id], array_column($list->json('data'), 'id'));
    }

    public function test_the_database_policies_hide_other_payments_and_refuse_writes(): void
    {
        $me = $this->makeUser();
        $other = $this->makeUser();
        $mine = $this->insertPayment($me);
        $theirs = $this->insertPayment($other);

        $this->assertSame([$mine->id], Rls::asUser($me, fn () => DB::table('payments')->pluck('id')->all()));
        $this->assertSame(0, Rls::asUser($me, fn () => DB::table('payments')->where('id', $theirs->id)->count()));

        foreach (['status' => 'succeeded'] as $column => $value) {
            try {
                Rls::asUser($me, fn () => DB::table('payments')->where('id', $mine->id)->update([$column => $value]));
                $this->fail('A user must not write a payment.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage());
            }
        }

        try {
            Rls::asUser($me, fn () => DB::table('payment_events')->count());
            $this->fail('payment_events is not exposed.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('permission denied', $e->getMessage());
        }
    }

    public function test_the_event_log_is_append_only(): void
    {
        $payment = $this->insertPayment($this->makeUser());
        $event = PaymentEvent::create(['payment_id' => $payment->id, 'provider' => 'wave', 'type' => 'webhook']);

        $this->expectException(QueryException::class);
        DB::table('payment_events')->where('id', $event->id)->update(['note' => 'edited']);
    }

    public function test_the_brick_states_gate_the_api_and_the_webhooks(): void
    {
        $this->fakeHttp(['api.wave.com/*' => Http::response(['id' => 'cos-9', 'wave_launch_url' => 'https://pay.wave.com/c/cos-9'], 200)]);
        $user = $this->actAs('user');
        $payment = $this->insertPayment($user);
        $body = $this->waveBody($payment, 'EVT-50');

        $this->setBrick('admins');
        $this->pay([], 'key-brick-0001')->assertNotFound();
        $this->send($this->device, 'GET', '/api/payments')->assertNotFound();
        $this->wave($body)->assertOk();

        $admin = $this->actAs('admin');
        $this->pay([], 'key-brick-0002')->assertCreated();
        $this->assertNotNull($admin);

        $this->setBrick('off');
        $this->pay([], 'key-brick-0003')->assertNotFound();
        $this->wave($this->waveBody($payment, 'EVT-51'))->assertNotFound();
        $this->send($this->device, 'GET', '/api/studio/payments')->assertNotFound();

        $this->setBrick('all');
        $this->actAs('user');
        $this->pay([], 'key-brick-0004')->assertCreated();
    }

    public function test_creation_is_rate_limited_per_user(): void
    {
        $this->fakeHttp(['api.wave.com/*' => Http::response(['id' => 'cos-r', 'wave_launch_url' => 'https://pay.wave.com/c/cos-r'], 200)]);
        config(['payments.create_per_hour' => 2]);
        $this->actAs('user');

        $this->pay([], 'key-rate-00001')->assertCreated();
        $this->pay([], 'key-rate-00002')->assertCreated();
        $this->pay([], 'key-rate-00003')->assertStatus(429);
    }

    // ---- Masking ----------------------------------------------------------------------

    public function test_nothing_secret_leaves_in_responses_or_the_event_log(): void
    {
        $this->fakeHttp([
            'sandbox.momodeveloper.mtn.com/collection/token/' => Http::response(['access_token' => 'mtn-bearer-secret', 'expires_in' => 3600], 200),
            'sandbox.momodeveloper.mtn.com/collection/v1_0/requesttopay' => Http::response('', 202),
            'sandbox.momodeveloper.mtn.com/collection/v1_0/requesttopay/*' => Http::response(['status' => 'FAILED', 'reason' => ['code' => 'PAYER_NOT_FOUND', 'message' => 'No payer 2250700000042 with token abcdefghijklmnopqrstuvwxyz0123']], 200),
        ]);
        $this->actAs('user');

        $id = $this->pay(['provider' => 'mtn_momo', 'currency' => 'XOF', 'phone' => self::PHONE], 'key-mask-00001')->assertCreated()->json('data.id');
        $this->send($this->device, 'POST', '/api/payments/'.$id.'/refresh')->assertOk()->assertJsonPath('data.status', 'failed');

        $everything = (string) json_encode([$this->send($this->device, 'GET', '/api/payments/'.$id)->json(), PaymentEvent::all()->toArray(), Payment::query()->first()->toArray()]);
        foreach (['2250700000042', '0700000042', 'mtn-bearer-secret', 'abcdefghijklmnopqrstuvwxyz0123', 'mtn-api-key', 'sub-key-1'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }

        $this->assertSame('No payer [number] with token [token]', PaymentScrubber::text('No payer +225 07 00 00 00 42 with token abcdefghijklmnopqrstuvwxyz0123'));
    }

    // ---- Refresh -------------------------------------------------------------------------

    public function test_refresh_asks_the_provider_and_is_throttled(): void
    {
        $user = $this->actAs('user');
        $payment = $this->insertPayment($user);
        $this->fakeHttp(['api.wave.com/*' => Http::response(['id' => $payment->provider_reference, 'payment_status' => 'succeeded', 'checkout_status' => 'complete', 'amount' => '5000', 'currency' => 'XOF'], 200)]);

        $this->send($this->device, 'POST', '/api/payments/'.$payment->id.'/refresh')->assertOk()->assertJsonPath('data.status', 'succeeded');

        for ($i = 0; $i < 12; $i++) {
            $last = $this->send($this->device, 'POST', '/api/payments/'.$payment->id.'/refresh');
        }
        $last->assertStatus(429);
    }

    // ---- Studio ----------------------------------------------------------------------------

    public function test_studio_shows_providers_payments_and_the_timeline(): void
    {
        $user = $this->makeUser();
        $this->insertPayment($user, ['status' => Payment::SUCCEEDED]);
        $failed = $this->insertPayment($user, ['status' => Payment::FAILED, 'amount' => 900, 'provider' => 'orange_money']);
        $confirmed = $this->insertPayment($user);
        $this->wave($this->waveBody($confirmed, 'EVT-60'))->assertOk();
        $this->actAs('admin');

        $cards = $this->send($this->device, 'GET', '/api/studio/payments')->assertOk()->json('data.providers');
        $wave = collect($cards)->firstWhere('provider', 'wave');
        $this->assertSame(['test', true, true], [$wave['mode'], $wave['configured'], $wave['supports_refund']]);
        $this->assertNotNull($wave['last_webhook_at']);
        $this->assertSame(100.0, (float) $wave['success_rate_24h']);
        $this->assertSame(0.0, (float) collect($cards)->firstWhere('provider', 'orange_money')['success_rate_24h']);
        $this->assertStringNotContainsString('whsec', (string) json_encode($cards));

        $items = $this->send($this->device, 'GET', '/api/studio/payments/items?provider=orange_money&status=failed&min_amount=500&max_amount=1000')->assertOk()->json('data.items');
        $this->assertSame([$failed->id], array_column($items, 'id'));
        $this->assertCount(0, $this->send($this->device, 'GET', '/api/studio/payments/items?status=pending&min_amount=999999')->json('data.items'));
        $this->assertGreaterThanOrEqual(3, $this->send($this->device, 'GET', '/api/studio/payments/items?from='.now()->subDay()->toDateString())->json('data.meta.total'));

        $detail = $this->send($this->device, 'GET', '/api/studio/payments/'.$confirmed->id)->assertOk();
        $this->assertSame('webhook', $detail->json('data.events.0.type'));
        $this->assertSame('valid', $detail->json('data.events.0.signature'));
    }

    public function test_studio_is_for_administrators(): void
    {
        $this->actAs('user');

        $this->send($this->device, 'GET', '/api/studio/payments')->assertForbidden();
        $this->send($this->device, 'GET', '/api/studio/payments/items')->assertForbidden();
    }

    public function test_an_administrator_refunds_a_wave_payment_only(): void
    {
        $user = $this->makeUser();
        $wave = $this->insertPayment($user, ['status' => Payment::SUCCEEDED, 'paid_at' => now()]);
        $orange = $this->insertPayment($user, ['status' => Payment::SUCCEEDED, 'provider' => 'orange_money']);
        $pending = $this->insertPayment($user);
        $this->actAs('admin');
        $this->fakeHttp(['api.wave.com/v1/checkout/sessions/*/refund' => Http::response('', 200)]);

        $this->send($this->device, 'POST', '/api/studio/payments/'.$orange->id.'/refund')->assertStatus(422)->assertJsonPath('code', 'refund_refused');
        $this->send($this->device, 'POST', '/api/studio/payments/'.$pending->id.'/refund')->assertStatus(422);
        $this->send($this->device, 'POST', '/api/studio/payments/'.$wave->id.'/refund')->assertOk()->assertJsonPath('data.status', 'refunded');

        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/'.$wave->provider_reference.'/refund'));
        $this->assertSame(Payment::REFUNDED, $wave->refresh()->status);
        $this->assertSame('refund', PaymentEvent::query()->where('payment_id', $wave->id)->where('to_status', 'refunded')->value('type'));

        $this->send($this->device, 'POST', '/api/studio/payments/'.$wave->id.'/refund')->assertStatus(422);
        $this->fakeHttp(['api.wave.com/*' => Http::response(['message' => 'nope'], 400)]);
        $again = $this->insertPayment($user, ['status' => Payment::SUCCEEDED]);
        $this->send($this->device, 'POST', '/api/studio/payments/'.$again->id.'/refund')->assertStatus(422);
        $this->assertSame(Payment::SUCCEEDED, $again->refresh()->status);
    }

    public function test_the_test_payment_is_only_for_a_provider_in_test_mode(): void
    {
        $this->fakeHttp(['api.wave.com/*' => Http::response(['id' => 'cos-t', 'wave_launch_url' => 'https://pay.wave.com/c/cos-t'], 200)]);
        $admin = $this->actAs('admin');

        $response = $this->send($this->device, 'POST', '/api/studio/payments/test', ['provider' => 'wave', 'amount' => 500, 'currency' => 'XOF'])->assertCreated();
        $this->assertSame($admin->id, Payment::query()->findOrFail($response->json('data.id'))->user_id);

        config(['payments.wave.mode' => 'production']);
        $this->send($this->device, 'POST', '/api/studio/payments/test', ['provider' => 'wave', 'amount' => 500, 'currency' => 'XOF'])->assertStatus(422)->assertJsonPath('code', 'test_mode_only');
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_studio_refresh_updates_one_payment(): void
    {
        $payment = $this->insertPayment($this->makeUser());
        $this->actAs('admin');
        $this->fakeHttp(['api.wave.com/*' => Http::response(['payment_status' => 'cancelled', 'checkout_status' => 'complete'], 200)]);

        $this->send($this->device, 'POST', '/api/studio/payments/'.$payment->id.'/refresh')->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    // ---- Settings, alerts, menu ----------------------------------------------------------------

    public function test_the_credentials_are_platform_settings_with_write_only_secrets(): void
    {
        $this->actAs('admin');

        $groups = collect($this->send($this->device, 'GET', '/api/studio/platform-settings')->assertOk()->json('data.groups'));
        $items = collect($groups->firstWhere('group', 'payments')['items'])->keyBy('key');

        $this->assertSame('secret', $items['payments_wave_api_key']['type']);
        $this->assertTrue($items['payments_wave_api_key']['configured']);
        $this->assertArrayNotHasKey('value', $items['payments_wave_api_key']);
        $this->assertSame(['test', 'production'], $items['payments_wave_mode']['values']);

        $this->send($this->device, 'PUT', '/api/studio/platform-settings', ['settings' => ['payments_wave_api_key' => 'new-wave-key-xyz', 'payments_wave_mode' => 'production']])->assertOk();

        $this->assertSame('new-wave-key-xyz', app(PlatformSettings::class)->effective('payments_wave_api_key') ?? config('payments.wave.api_key'));
        $this->assertStringNotContainsString('new-wave-key-xyz', (string) $this->send($this->device, 'GET', '/api/studio/platform-settings')->getContent());
        $this->assertStringNotContainsString('new-wave-key-xyz', (string) DB::table('platform_settings')->where('key', 'payments_wave_api_key')->value('value'));
        $this->send($this->device, 'PUT', '/api/studio/platform-settings', ['settings' => ['payments_wave_mode' => 'sandbox']])->assertStatus(422);
        $this->send($this->device, 'PUT', '/api/studio/platform-settings', ['settings' => ['payments_enabled_providers' => 'wave,paypal']])->assertStatus(422);
    }

    public function test_the_failure_rate_metric_and_its_disabled_default_rule(): void
    {
        $this->assertContains('payment_failure_rate', MetricCatalogue::keys());
        $user = $this->makeUser();
        $this->assertSame(['status' => 'value', 'value' => 0.0], app(MetricReader::class)->read('payment_failure_rate', 60));

        foreach ([Payment::SUCCEEDED, Payment::SUCCEEDED, Payment::SUCCEEDED, Payment::FAILED, Payment::CANCELLED, Payment::PENDING] as $status) {
            $this->insertPayment($user, ['status' => $status]);
        }
        $this->insertPayment($user, ['status' => Payment::FAILED, 'created_at' => now()->subHours(3)]);

        $this->assertSame(25.0, app(MetricReader::class)->read('payment_failure_rate', 60)['value']);

        $rules = AlertRule::query()->where('metric', 'payment_failure_rate')->get();
        $this->assertCount(1, $rules);
        $this->assertFalse((bool) $rules[0]->enabled);
        (require database_path('migrations/2026_11_20_100200_seed_payment_alert_rule.php'))->up();
        $this->assertSame(1, AlertRule::query()->where('metric', 'payment_failure_rate')->count());
    }

    public function test_the_sidebar_entry_exists_and_follows_the_brick(): void
    {
        $this->assertSame('payments', PlatformFeatures::brickOfMenu('studio-payments'));
        $this->assertSame('/index/studio/payments', PlatformFeatures::catalogue()['payments']['route']);
        $this->assertSame(PlatformFeatures::STATES, PlatformFeatures::statesOf('payments'));
    }

    // ---- Helpers ------------------------------------------------------------------------------------

    // ---- Review fixes -------------------------------------------------------------------

    public function test_the_reconciliation_reads_the_newest_event_to_know_the_provider_is_unreachable(): void
    {
        $user = $this->makeUser();
        $down = $this->insertPayment($user, ['created_at' => now()->subMinutes(45), 'provider_reference' => 'cos-down-a']);
        $this->fakeHttp(['api.wave.com/*' => Http::response('down', 503)]);

        $report = app(PaymentReconciler::class)->run();

        $this->assertSame(0, $report['expired']);
        $this->assertSame(Payment::PENDING, $down->refresh()->status);
        $this->assertStringStartsWith('status_failed', (string) PaymentEvent::query()->where('payment_id', $down->id)->orderByDesc('id')->value('note'));
    }

    public function test_a_recently_expired_payment_is_asked_again_and_a_paid_one_becomes_succeeded(): void
    {
        $user = $this->makeUser();
        $paid = $this->insertPayment($user, ['status' => Payment::EXPIRED, 'created_at' => now()->subHours(3), 'provider_reference' => 'cos-lost']);
        $old = $this->insertPayment($user, ['status' => Payment::EXPIRED, 'created_at' => now()->subDays(3), 'provider_reference' => 'cos-ancient']);
        $recent = $this->insertPayment($user, ['status' => Payment::EXPIRED, 'created_at' => now()->subHours(3), 'last_checked_at' => now()->subMinutes(10), 'provider_reference' => 'cos-recent']);
        $this->fakeHttp(['api.wave.com/v1/checkout/sessions/cos-lost' => Http::response(['id' => 'cos-lost', 'payment_status' => 'succeeded', 'checkout_status' => 'complete', 'amount' => '5000', 'currency' => 'XOF'], 200)]);

        $report = app(PaymentReconciler::class)->run();

        $this->assertSame(1, $report['rechecked']);
        $this->assertSame(Payment::SUCCEEDED, $paid->refresh()->status);
        $this->assertNotNull($paid->paid_at);
        $this->assertSame(Payment::EXPIRED, $old->refresh()->status);
        $this->assertSame(Payment::EXPIRED, $recent->refresh()->status);
        Http::assertSentCount(1);
    }

    public function test_an_expired_payment_stays_expired_when_the_provider_amount_differs(): void
    {
        $paid = $this->insertPayment($this->makeUser(), ['status' => Payment::EXPIRED, 'created_at' => now()->subHours(1), 'provider_reference' => 'cos-other']);
        $this->fakeHttp(['api.wave.com/*' => Http::response(['id' => 'cos-other', 'payment_status' => 'succeeded', 'checkout_status' => 'complete', 'amount' => '1', 'currency' => 'XOF'], 200)]);

        app(PaymentReconciler::class)->run();

        $this->assertSame(Payment::EXPIRED, $paid->refresh()->status);
    }

    public function test_accented_text_near_the_limits_never_overflows_and_the_status_change_is_recorded(): void
    {
        $this->actAs('user');
        $description = str_repeat('é', 140);

        $this->fakeHttp(['api.wave.com/*' => Http::response(['code' => 'request-validation-error', 'message' => str_repeat('Échec du paiement à cause d’un problème côté opérateur. ', 8)], 400)]);
        $response = $this->pay(['provider' => 'wave', 'description' => $description], 'key-accent-0001')->assertCreated();
        $response->assertJsonPath('data.status', 'failed');
        $this->assertSame($description, $response->json('data.description'));
        $this->assertGreaterThan(100, mb_strlen((string) $response->json('data.failure_reason')));

        $payment = $this->insertPayment($this->makeUser(), ['description' => str_repeat('é', 140), 'failure_reason' => str_repeat('é', 200)]);
        $after = app(PaymentService::class)->observe($payment->id, PaymentEvent::SYSTEM, new StatusResult(Payment::FAILED, 'failed', str_repeat('é', 5000)), ['note' => str_repeat('à', 5000)]);

        $this->assertSame(Payment::FAILED, $after->status);
        $this->assertSame(200, mb_strlen((string) $after->failure_reason));
        $event = PaymentEvent::query()->where('payment_id', $payment->id)->orderByDesc('id')->first();
        $this->assertSame([Payment::PENDING, Payment::FAILED], [$event->from_status, $event->to_status]);
        $this->assertSame(200, mb_strlen((string) $event->note));
    }

    public function test_a_refund_moves_to_refunding_before_wave_is_called_and_a_second_one_is_refused(): void
    {
        $wave = $this->insertPayment($this->makeUser(), ['status' => Payment::SUCCEEDED, 'paid_at' => now()]);
        $this->actAs('admin');
        $seen = [];
        $this->fakeHttp(['api.wave.com/*/refund' => function () use ($wave, &$seen) {
            // The state Wave's call finds the payment in, and a second click made meanwhile.
            $seen[] = Payment::query()->whereKey($wave->id)->value('status');
            $seen[] = $this->send($this->device, 'POST', '/api/studio/payments/'.$wave->id.'/refund')->assertStatus(409)->json('code');

            return Http::response('', 200);
        }]);

        $this->send($this->device, 'POST', '/api/studio/payments/'.$wave->id.'/refund')->assertOk()->assertJsonPath('data.status', 'refunded');

        $this->assertSame([Payment::REFUNDING, 'refund_in_progress'], $seen);
        $this->assertSame(
            [[Payment::SUCCEEDED, Payment::REFUNDING], [Payment::REFUNDING, Payment::REFUNDED]],
            PaymentEvent::query()->where('payment_id', $wave->id)->where('type', 'refund')->orderBy('id')->get()->map(fn ($e) => [$e->from_status, $e->to_status])->all(),
        );
    }

    public function test_a_refund_refused_by_wave_goes_back_to_succeeded_with_the_reason_in_an_event(): void
    {
        $wave = $this->insertPayment($this->makeUser(), ['status' => Payment::SUCCEEDED, 'paid_at' => now()]);
        $paidAt = $wave->refresh()->paid_at;
        $this->actAs('admin');
        $this->fakeHttp(['api.wave.com/*' => Http::response(['message' => 'Solde insuffisant pour rembourser'], 400)]);

        $this->send($this->device, 'POST', '/api/studio/payments/'.$wave->id.'/refund')->assertStatus(422)->assertJsonPath('code', 'refund_refused');

        $wave->refresh();
        $this->assertSame(Payment::SUCCEEDED, $wave->status);
        $this->assertEquals($paidAt, $wave->paid_at);
        $this->assertNull($wave->failure_reason);
        $last = PaymentEvent::query()->where('payment_id', $wave->id)->orderByDesc('id')->first();
        $this->assertSame([Payment::REFUNDING, Payment::SUCCEEDED], [$last->from_status, $last->to_status]);
        $this->assertStringContainsString('refund_refused', (string) $last->note);
        $this->assertStringContainsString('Solde insuffisant', (string) $last->note);
    }

    public function test_a_refund_that_times_out_stays_refunding_until_a_refresh_or_the_reconciliation_settles_it(): void
    {
        $user = $this->makeUser();
        $first = $this->insertPayment($user, ['status' => Payment::SUCCEEDED, 'paid_at' => now()]);
        $second = $this->insertPayment($user, ['status' => Payment::SUCCEEDED, 'paid_at' => now()]);
        $this->actAs('admin');
        $this->fakeHttp(['api.wave.com/*' => Http::response('gateway timeout', 504)]);

        $this->send($this->device, 'POST', '/api/studio/payments/'.$first->id.'/refund')->assertStatus(502)->assertJsonPath('code', 'refund_unconfirmed');
        $this->send($this->device, 'POST', '/api/studio/payments/'.$second->id.'/refund')->assertStatus(502);
        $this->assertSame(Payment::REFUNDING, $first->refresh()->status);

        // Another click while it is unresolved: refused, Wave not called.
        $this->fakeHttp();
        $this->send($this->device, 'POST', '/api/studio/payments/'.$first->id.'/refund')->assertStatus(409);
        Http::assertNothingSent();

        // A late webhook never moves a refunding payment.
        $this->wave($this->waveBody($first, 'EVT-REF-1'))->assertOk();
        $this->assertSame(Payment::REFUNDING, $first->refresh()->status);

        // A refresh asks Wave again (a repeated refund answers 200 again).
        $this->fakeHttp(['api.wave.com/*' => Http::response('', 200)]);
        $this->send($this->device, 'POST', '/api/studio/payments/'.$first->id.'/refresh')->assertOk()->assertJsonPath('data.status', 'refunded');

        // The reconciliation settles the other one.
        $second->forceFill(['updated_at' => now()->subMinutes(10)])->saveQuietly();
        $report = app(PaymentReconciler::class)->run();
        $this->assertSame(1, $report['refunds']);
        $this->assertSame(Payment::REFUNDED, $second->refresh()->status);
    }

    public function test_a_success_whose_amount_cannot_be_read_is_not_applied(): void
    {
        $payment = $this->insertPayment($this->makeUser());

        $this->wave($this->waveBody($payment, 'EVT-BAD-AMOUNT', 'succeeded', 'five thousand'))->assertOk();

        $this->assertSame(Payment::PENDING, $payment->refresh()->status);
        $this->assertSame('amount_mismatch', PaymentEvent::query()->where('payment_id', $payment->id)->where('external_id', 'EVT-BAD-AMOUNT')->value('note'));
    }

    public function test_an_account_reads_its_payments_without_the_secret_columns(): void
    {
        $me = $this->makeUser();
        $mine = $this->insertPayment($me);

        $this->assertSame([$mine->id], Rls::asUser($me, fn () => DB::table('payments')->select(Payment::USER_COLUMNS)->pluck('id')->all()));

        foreach (['provider_data', 'request_hash', 'idempotency_key'] as $column) {
            try {
                Rls::asUser($me, fn () => DB::table('payments')->select($column)->get());
                $this->fail("{$column} must not be readable by an account.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage());
            }
        }
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }

    private function fakeHttp(array $stubs = []): void
    {
        Http::swap(new Factory);
        Http::fake($stubs === [] ? null : $stubs);
    }

    /**
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    private function body(array $over = []): array
    {
        return $over + ['provider' => 'wave', 'amount' => 5000, 'currency' => 'XOF', 'description' => 'Invoice 12'];
    }

    private function pay(array $over, string $key): TestResponse
    {
        return $this->send($this->device, 'POST', '/api/payments', $this->body($over), ['Idempotency-Key' => $key]);
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private function insertPayment(User $user, array $attrs = []): Payment
    {
        return Payment::create($attrs + [
            'user_id' => $user->id,
            'provider' => 'wave',
            'status' => Payment::PENDING,
            'amount' => 5000,
            'currency' => 'XOF',
            'idempotency_key' => 'k-'.Str::random(20),
            'request_hash' => hash('sha256', Str::random(10)),
            'reference' => 'P'.strtoupper(Str::random(15)),
            'provider_reference' => 'cos-'.Str::random(10),
        ]);
    }

    private function waveBody(Payment $payment, string $eventId, string $status = 'succeeded', string $amount = '5000'): string
    {
        return (string) json_encode(['id' => $eventId, 'type' => 'checkout.session.completed', 'data' => [
            'id' => $payment->provider_reference, 'client_reference' => $payment->reference, 'amount' => $amount, 'currency' => 'XOF',
            'payment_status' => $status, 'checkout_status' => 'complete', 'transaction_id' => 'TX1',
        ]]);
    }

    private function wave(string $body, ?string $secret = null, ?int $at = null, ?string $signature = null, bool $header = true): TestResponse
    {
        $time = (string) ($at ?? time());
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        if ($header) {
            $server['HTTP_WAVE_SIGNATURE'] = 't='.$time.',v1='.($signature ?? hash_hmac('sha256', $time.$body, $secret ?? self::WAVE_SECRET));
        }

        return $this->call('POST', '/api/payments/webhooks/wave', [], [], [], $server, $body);
    }

    private function setBrick(string $state): void
    {
        PlatformSetting::query()->updateOrCreate(['key' => 'feature_payments'], ['value' => json_encode($state)]);
        app(PlatformSettings::class)->flush();
        app()->forgetInstance(PlatformFeatures::class);
    }
}
