<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\CreatePaymentRequest;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\PaymentConflict;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The payments of the signed-in account (brick `payments`).
 *
 * - POST /api/payments               creates one (header Idempotency-Key required)
 * - GET  /api/payments               own payments, newest first, paged
 * - GET  /api/payments/{id}          one of the own payments (404 for any other)
 * - POST /api/payments/{id}/refresh  asks the provider where it stands (throttled)
 *
 * The reads run under the `rls` middleware: the database refuses the rows of
 * somebody else on top of the explicit filter. The writes are the server's.
 * A response never carries a token, a full phone number or an internal key.
 */
class PaymentController extends Controller
{
    public const PER_PAGE = 20;

    public function index(Request $request): JsonResponse
    {
        $page = Payment::query()->select(Payment::USER_COLUMNS)
            ->where('user_id', $this->user($request)->getKey())
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return new JsonResponse([
            'data' => $page->getCollection()->map(fn (Payment $p): array => $p->toApi())->all(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => self::PER_PAGE],
        ]);
    }

    public function show(Request $request, string $payment): JsonResponse
    {
        return new JsonResponse(['data' => $this->own($request, $payment, true)->toApi()]);
    }

    public function store(CreatePaymentRequest $request, PaymentService $payments): JsonResponse
    {
        try {
            $result = $payments->create($this->user($request), $request->payload(), (string) $request->header('Idempotency-Key'));
        } catch (PaymentConflict $e) {
            return new JsonResponse(['message' => $e->getMessage(), 'code' => 'idempotency_conflict'], 409);
        }

        return (new JsonResponse(['data' => $result['payment']->toApi()], $result['replayed'] ? 200 : 201))
            ->header('Idempotent-Replayed', $result['replayed'] ? 'true' : 'false');
    }

    public function refresh(Request $request, string $payment, PaymentService $payments): JsonResponse
    {
        return new JsonResponse(['data' => $payments->refresh($this->own($request, $payment))->toApi()]);
    }

    private function own(Request $request, string $id, bool $columnsOfAnAccount = false): Payment
    {
        abort_unless(Str::isUuid($id), 404);

        return Payment::query()->when($columnsOfAnAccount, fn ($query) => $query->select(Payment::USER_COLUMNS))->where('user_id', $this->user($request)->getKey())->whereKey($id)->firstOrFail();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
