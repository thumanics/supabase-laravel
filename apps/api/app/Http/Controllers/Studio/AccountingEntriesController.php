<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Models\Accounting\Entry;
use App\Models\Accounting\EntryLine;
use App\Models\User;
use App\Services\Accounting\AccountingException;
use App\Services\Accounting\EntryService;
use App\Services\Payments\PaymentMoney;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Studio > Comptabilité > Écritures (administrators).
 *
 * - GET    /api/studio/accounting/entries                 list (status, journal, from, to, q, account; page)
 * - GET    /api/studio/accounting/entries/{id}            one entry with its lines
 * - POST   /api/studio/accounting/entries                 a draft (manual entry, OD journal for instance)
 * - DELETE /api/studio/accounting/entries/{id}            a draft only
 * - POST   /api/studio/accounting/entries/{id}/validate   piece number, immutable (reauth)
 * - POST   /api/studio/accounting/entries/{id}/reverse    contre-passation (reauth)
 */
class AccountingEntriesController extends AccountingController
{
    public const PER_PAGE = 25;

    public function index(Request $request): JsonResponse
    {
        $query = Entry::query()->with(['journal', 'fiscalYear'])
            ->withSum('lines as total_debit', 'debit')
            ->orderByDesc('entry_date')->orderByDesc('id');

        if (in_array($request->query('status'), [Entry::DRAFT, Entry::VALIDATED], true)) {
            $query->where('status', (string) $request->query('status'));
        }
        if (is_string($request->query('journal')) && $request->query('journal') !== '') {
            $query->whereHas('journal', fn ($q) => $q->where('code', (string) $request->query('journal')));
        }
        foreach (['from' => '>=', 'to' => '<='] as $name => $operator) {
            $date = $request->query($name);
            if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
                $query->whereDate('entry_date', $operator, $date);
            }
        }
        if (is_string($request->query('q')) && trim((string) $request->query('q')) !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $request->query('q'))).'%';
            $query->where(fn ($q) => $q->where('label', 'ilike', $like)->orWhere('piece_ref', 'ilike', $like));
        }
        if (is_string($request->query('account')) && preg_match('/^\d{1,12}$/', (string) $request->query('account')) === 1) {
            $number = (string) $request->query('account');
            $query->whereHas('lines.account', fn ($q) => $q->where('number', 'like', $number.'%'));
        }

        $page = $query->paginate(self::PER_PAGE);

        return new JsonResponse(['data' => [
            'items' => $page->getCollection()->map(fn (Entry $e): array => $this->entryRow($e))->all(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => self::PER_PAGE],
        ]]);
    }

    public function show(int $entry): JsonResponse
    {
        return new JsonResponse(['data' => $this->detail(Entry::query()->findOrFail($entry))]);
    }

    public function store(Request $request, EntryService $entries): JsonResponse
    {
        $data = $request->validate([
            'journal' => ['required', 'string', 'max:8'],
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'label' => ['required', 'string', 'max:500'],
            'piece_ref' => ['nullable', 'string', 'max:200'],
            'currency' => ['required', 'string', 'size:3'],
            'lines' => ['required', 'array', 'min:2', 'max:200'],
            'lines.*.account' => ['required', 'string', 'regex:/^[1-9][0-9]{0,11}$/'],
            'lines.*.debit' => ['nullable', 'integer', 'min:0', 'max:999999999999999'],
            'lines.*.credit' => ['nullable', 'integer', 'min:0', 'max:999999999999999'],
            'lines.*.label' => ['nullable', 'string', 'max:500'],
            'lines.*.third_party' => ['nullable', 'string', 'max:100'],
        ]);

        if (! PaymentMoney::known(strtoupper($data['currency']))) {
            return new JsonResponse(['message' => 'Unknown currency.', 'code' => AccountingException::INVALID_ENTRY], 422);
        }

        /** @var User $admin */
        $admin = $request->user();

        try {
            $entry = $entries->create([
                'journal' => $data['journal'],
                'date' => Carbon::parse($data['entry_date']),
                'label' => $data['label'],
                'piece_ref' => $data['piece_ref'] ?? null,
                'currency' => $data['currency'],
            ], array_map(fn (array $l): array => [
                'account' => $l['account'],
                'debit' => (int) ($l['debit'] ?? 0),
                'credit' => (int) ($l['credit'] ?? 0),
                'label' => $l['label'] ?? null,
                'third_party' => $l['third_party'] ?? null,
            ], $data['lines']), $admin->id);
        } catch (AccountingException $e) {
            return $this->refuse($e);
        }

        $this->audit($request, 'entry_created', ['entry' => $entry->id]);

        return new JsonResponse(['data' => $this->detail($entry)], 201);
    }

    public function destroy(Request $request, int $entry, EntryService $entries): JsonResponse
    {
        $model = Entry::query()->findOrFail($entry);

        try {
            $entries->delete($model);
        } catch (AccountingException $e) {
            return $this->refuse($e);
        }

        $this->audit($request, 'entry_deleted', ['entry' => $model->id]);

        return new JsonResponse(['data' => ['id' => $model->id]]);
    }

    public function validateEntry(Request $request, int $entry, EntryService $entries): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();

        try {
            $model = $entries->validate(Entry::query()->findOrFail($entry), $admin->id);
        } catch (AccountingException $e) {
            return $this->refuse($e);
        }

        $this->audit($request, 'entry_validated', ['entry' => $model->id, 'number' => $model->number]);

        return new JsonResponse(['data' => $this->detail($model)]);
    }

    public function reverse(Request $request, int $entry, EntryService $entries): JsonResponse
    {
        $data = $request->validate(['entry_date' => ['nullable', 'date_format:Y-m-d']]);

        /** @var User $admin */
        $admin = $request->user();
        $model = Entry::query()->findOrFail($entry);

        try {
            $reversal = $entries->reverse($model, isset($data['entry_date']) ? Carbon::parse($data['entry_date']) : Carbon::today(), $admin->id);
        } catch (AccountingException $e) {
            return $this->refuse($e);
        }

        $this->audit($request, 'entry_reversed', ['entry' => $model->id, 'reversal' => $reversal->id]);

        return new JsonResponse(['data' => $this->detail($reversal)], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Entry $entry): array
    {
        $entry->load(['journal', 'fiscalYear', 'lines.account']);
        $reversal = Entry::query()->where('reverses_entry_id', $entry->id)->value('id');

        return array_merge($this->entryRow($entry), [
            'reversed_by' => $reversal,
            'lines' => $entry->lines->map(fn (EntryLine $l): array => [
                'line_no' => $l->line_no,
                'account' => $l->account->number,
                'account_label' => $l->account->label,
                'label' => $l->label,
                'debit' => $l->debit,
                'credit' => $l->credit,
                'currency' => $l->currency,
                'third_party' => $l->third_party,
            ])->all(),
            'total' => (int) $entry->lines->sum('debit'),
        ]);
    }
}
