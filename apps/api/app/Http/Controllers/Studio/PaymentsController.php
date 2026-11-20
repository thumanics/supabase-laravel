<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\PaymentTestRequest;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\User;
use App\Services\Payments\PaymentConflict;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentMoney;
use App\Services\Payments\PaymentProviders;
use App\Services\Payments\PaymentScrubber;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Studio > Paiements (administrators).
 *
 * - GET  /api/studio/payments                  provider cards (mode, configured, last webhook, 24 h success)
 * - GET  /api/studio/payments/items            the payments (filters: status, provider, from, to, min_amount, max_amount; page)
 * - GET  /api/studio/payments/{id}             one payment with its event timeline
 * - POST /api/studio/payments/{id}/refresh     asks the provider
 * - POST /api/studio/payments/{id}/refund      refund (Wave only; reauth)
 * - POST /api/studio/payments/test             a test payment, test mode only (reauth)
 *
 * No secret, token or full phone number in any response.
 */
class PaymentsController extends Controller
{
    public const PER_PAGE = 25;

    public function index(PaymentProviders $providers): JsonResponse
    {
        $since = now()->subDay();
        $counts = Payment::query()->where('created_at', '>=', $since)
            ->selectRaw('provider, status, count(*) as total')->groupBy('provider', 'status')->get();
        $lastWebhooks = PaymentEvent::query()->where('type', PaymentEvent::WEBHOOK)
            ->selectRaw('provider, max(created_at) as at')->groupBy('provider')->pluck('at', 'provider');

        $cards = [];

        foreach (PaymentProviders::ALL as $name) {
            $gateway = $providers->gateway($name);
            $mine = $counts->where('provider', $name)->pluck('total', 'status');
            $ended = (int) ($mine[Payment::SUCCEEDED] ?? 0) + (int) ($mine[Payment::REFUNDING] ?? 0) + (int) ($mine[Payment::REFUNDED] ?? 0) + (int) ($mine[Payment::FAILED] ?? 0)
                + (int) ($mine[Payment::EXPIRED] ?? 0) + (int) ($mine[Payment::CANCELLED] ?? 0);
            $won = (int) ($mine[Payment::SUCCEEDED] ?? 0) + (int) ($mine[Payment::REFUNDING] ?? 0) + (int) ($mine[Payment::REFUNDED] ?? 0);

            $cards[] = [
                'provider' => $name,
                'mode' => $providers->mode($name),
                'enabled' => $providers->isEnabled($name),
                'configured' => $gateway->configured(),
                'currencies' => $gateway->currencies(),
                'requires_phone' => $gateway->requiresPhone(),
                'supports_refund' => $gateway->supportsRefund(),
                'webhook_url' => rtrim((string) config('app.url'), '/').route('payments.webhooks', ['provider' => $name], false),
                'last_webhook_at' => isset($lastWebhooks[$name]) ? Carbon::parse($lastWebhooks[$name])->toIso8601String() : null,
                'count_24h' => (int) $mine->sum(),
                'pending_24h' => (int) ($mine[Payment::PENDING] ?? 0),
                'success_rate_24h' => $ended > 0 ? round($won * 100 / $ended, 1) : null,
            ];
        }

        return new JsonResponse(['data' => [
            'providers' => $cards,
            'meta' => [
                'statuses' => Payment::STATUSES,
                'ttl_minutes' => (int) config('payments.ttl_minutes', 30),
                'currencies' => array_keys(PaymentMoney::EXPONENTS),
                'exponents' => PaymentMoney::EXPONENTS,
            ],
        ]]);
    }

    public function items(Request $request): JsonResponse
    {
        $query = Payment::query()->with('user:id,first_name,last_name')->orderByDesc('created_at')->orderByDesc('id');

        if (in_array($request->query('status'), Payment::STATUSES, true)) {
            $query->where('status', (string) $request->query('status'));
        }
        if (in_array($request->query('provider'), PaymentProviders::ALL, true)) {
            $query->where('provider', (string) $request->query('provider'));
        }
        foreach (['from' => '>=', 'to' => '<='] as $name => $operator) {
            $date = $request->query($name);
            if (is_string($date) && strtotime($date) !== false) {
                $query->where('created_at', $operator, Carbon::parse($date)->utc());
            }
        }
        foreach (['min_amount' => '>=', 'max_amount' => '<='] as $name => $operator) {
            $amount = $request->query($name);
            if (is_string($amount) && ctype_digit($amount) && strlen($amount) <= 15) {
                $query->where('amount', $operator, (int) $amount);
            }
        }

        $page = $query->paginate(self::PER_PAGE);

        return new JsonResponse(['data' => [
            'items' => $page->getCollection()->map(fn (Payment $p): array => $this->row($p))->all(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => self::PER_PAGE],
        ]]);
    }

    public function show(string $payment): JsonResponse
    {
        return new JsonResponse(['data' => $this->detail($this->find($payment))]);
    }

    public function refresh(string $payment, PaymentService $payments): JsonResponse
    {
        return new JsonResponse(['data' => $this->detail($payments->refresh($this->find($payment)))]);
    }

    public function refund(Request $request, string $payment, PaymentService $payments): JsonResponse
    {
        $model = $this->find($payment);

        try {
            $model = $payments->refund($model);
        } catch (PaymentConflict $e) {
            return new JsonResponse(['message' => $e->getMessage(), 'code' => 'refund_in_progress'], 409);
        } catch (PaymentGatewayException $e) {
            return new JsonResponse(
                ['message' => PaymentScrubber::text($e->getMessage()), 'code' => $e->definitive ? 'refund_refused' : 'refund_unconfirmed'],
                $e->definitive ? 422 : 502,
            );
        }

        activity('studio')
            ->causedBy($request->user())
            ->event('payments.refunded')
            ->withProperties(['payment' => $model->id, 'provider' => $model->provider, 'amount' => $model->amount, 'currency' => $model->currency, 'ip' => $request->ip()])
            ->log('studio payments');

        return new JsonResponse(['data' => $this->detail($model)]);
    }

    public function test(PaymentTestRequest $request, PaymentProviders $providers, PaymentService $payments): JsonResponse
    {
        $provider = (string) $request->validated('provider');

        if ($providers->mode($provider) !== 'test') {
            return new JsonResponse(['message' => 'Test payments are only available while the provider is in test mode.', 'code' => 'test_mode_only'], 422);
        }

        /** @var User $admin */
        $admin = $request->user();
        $result = $payments->create($admin, [
            'provider' => $provider,
            'amount' => (int) $request->validated('amount'),
            'currency' => (string) $request->validated('currency'),
            'phone' => $request->validated('phone'),
            'description' => 'Studio test',
            'metadata' => ['source' => 'studio'],
        ], 'studio-test-'.Str::uuid());

        activity('studio')
            ->causedBy($admin)
            ->event('payments.test_created')
            ->withProperties(['payment' => $result['payment']->id, 'provider' => $provider, 'ip' => $request->ip()])
            ->log('studio payments');

        return new JsonResponse(['data' => $this->detail($result['payment'])], 201);
    }

    private function find(string $id): Payment
    {
        abort_unless(Str::isUuid($id), 404);

        return Payment::query()->whereKey($id)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Payment $p): array
    {
        $user = $p->user;

        return $p->toApi() + [
            'user' => $user === null ? null : ['id' => $user->id, 'name' => trim($user->first_name.' '.$user->last_name)],
            'provider_status' => $p->provider_status,
            'last_checked_at' => $p->last_checked_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Payment $p): array
    {
        $p->load('user:id,first_name,last_name');

        return $this->row($p) + [
            'provider_reference' => $p->provider_reference,
            'events' => $p->events()->get()->map(fn (PaymentEvent $e): array => [
                'id' => $e->id,
                'type' => $e->type,
                'signature' => $e->signature,
                'from_status' => $e->from_status,
                'to_status' => $e->to_status,
                'provider_status' => $e->provider_status,
                'note' => $e->note,
                'created_at' => $e->created_at?->toIso8601String(),
            ])->all(),
        ];
    }
}
