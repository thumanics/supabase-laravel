<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Models\Accounting\Account;
use App\Models\Accounting\Entry;
use App\Models\Accounting\Journal;
use App\Services\Payments\PaymentMoney;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Writes the entries. Every rule here is also held by the database (balance,
 * immutability, closed periods, unique source): the service gives the clean
 * refusal, the database is the last word.
 *
 * Piece numbers are given at validation, from `accounting_sequences`, whose
 * row is locked until the transaction that validates ends: the numbers of a
 * journal and a fiscal year are 1, 2, 3... without a gap, whatever the number
 * of concurrent validations (a rolled back validation gives its number back).
 */
class EntryService
{
    public function __construct(private readonly FiscalCalendar $calendar) {}

    /**
     * Creates a draft (or, with $validate, a validated entry) with its lines.
     *
     * $head: journal (Journal|code), date (Carbon), label, piece_ref?, currency,
     * source? [type, id, kind], reverses_entry_id?
     * $lines: account (Account|number), debit, credit, label?, third_party?
     *
     * @param  array<string, mixed>  $head
     * @param  list<array<string, mixed>>  $lines
     *
     * @throws AccountingException
     */
    public function create(array $head, array $lines, ?int $userId = null, bool $validate = false): Entry
    {
        $journal = $head['journal'] instanceof Journal ? $head['journal'] : Journal::query()->where('code', (string) $head['journal'])->first();

        if (! $journal instanceof Journal || ! $journal->active) {
            throw new AccountingException(AccountingException::INVALID_JOURNAL);
        }

        $date = $head['date'] instanceof Carbon ? $head['date']->copy()->startOfDay() : Carbon::parse((string) $head['date'])->startOfDay();
        $currency = strtoupper((string) ($head['currency'] ?? ''));
        $label = trim((string) ($head['label'] ?? ''));

        if ($label === '' || ! PaymentMoney::known($currency)) {
            throw new AccountingException(AccountingException::INVALID_ENTRY);
        }

        $rows = $this->checkedLines($lines, $currency);
        $period = $this->calendar->periodFor($date);

        if ($period->isClosed()) {
            throw new AccountingException(AccountingException::PERIOD_CLOSED);
        }

        $source = $head['source'] ?? null;

        return DB::transaction(function () use ($journal, $date, $label, $currency, $head, $rows, $period, $userId, $validate, $source): Entry {
            $entry = Entry::query()->create([
                'journal_id' => $journal->id,
                'fiscal_year_id' => $period->fiscal_year_id,
                'entry_date' => $date->toDateString(),
                'label' => $label,
                'piece_ref' => isset($head['piece_ref']) && $head['piece_ref'] !== '' ? (string) $head['piece_ref'] : null,
                'currency' => $currency,
                'status' => Entry::DRAFT,
                'source_type' => $source[0] ?? null,
                'source_id' => isset($source[1]) ? (string) $source[1] : null,
                'source_kind' => $source[2] ?? null,
                'reverses_entry_id' => $head['reverses_entry_id'] ?? null,
                'created_by' => $userId,
            ]);

            $entry->lines()->createMany($rows);

            return $validate ? $this->validate($entry, $userId) : $entry;
        });
    }

    /**
     * Replaces the lines (and the label, date, piece) of a draft.
     *
     * @param  array<string, mixed>  $head
     * @param  list<array<string, mixed>>  $lines
     *
     * @throws AccountingException
     */
    public function update(Entry $entry, array $head, array $lines): Entry
    {
        $rows = $this->checkedLines($lines, $entry->currency);

        return DB::transaction(function () use ($entry, $head, $rows): Entry {
            $locked = Entry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($locked->isValidated()) {
                throw new AccountingException(AccountingException::ALREADY_VALIDATED);
            }

            $date = isset($head['date']) ? Carbon::parse((string) $head['date'])->startOfDay() : $locked->entry_date->copy();
            $period = $this->calendar->periodFor($date);

            if ($period->isClosed()) {
                throw new AccountingException(AccountingException::PERIOD_CLOSED);
            }

            $locked->forceFill([
                'entry_date' => $date->toDateString(),
                'fiscal_year_id' => $period->fiscal_year_id,
                'label' => isset($head['label']) ? trim((string) $head['label']) : $locked->label,
                'piece_ref' => array_key_exists('piece_ref', $head) ? ($head['piece_ref'] !== '' ? $head['piece_ref'] : null) : $locked->piece_ref,
            ])->save();

            $locked->lines()->delete();
            $locked->lines()->createMany($rows);

            return $locked->refresh();
        });
    }

    /**
     * @throws AccountingException
     */
    public function delete(Entry $entry): void
    {
        DB::transaction(function () use ($entry): void {
            $locked = Entry::query()->whereKey($entry->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            if ($locked->isValidated()) {
                throw new AccountingException(AccountingException::ALREADY_VALIDATED);
            }

            $locked->delete();
        });
    }

    /**
     * Gives the entry its piece number and freezes it.
     *
     * @throws AccountingException
     */
    public function validate(Entry $entry, ?int $userId): Entry
    {
        return DB::transaction(function () use ($entry, $userId): Entry {
            $locked = Entry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($locked->isValidated()) {
                return $locked;
            }

            if ($this->calendar->periodFor($locked->entry_date)->isClosed()) {
                throw new AccountingException(AccountingException::PERIOD_CLOSED);
            }

            $this->assertBalanced($locked);

            $locked->forceFill([
                'number' => $this->nextNumber($locked->journal_id, $locked->fiscal_year_id),
                'status' => Entry::VALIDATED,
                'validated_by' => $userId,
                'validated_at' => now(),
            ])->save();

            return $locked;
        });
    }

    /**
     * Validates several drafts in one transaction, in the order given.
     *
     * @param  list<int>  $ids
     */
    public function validateMany(array $ids, ?int $userId): int
    {
        return DB::transaction(function () use ($ids, $userId): int {
            $count = 0;

            foreach ($ids as $id) {
                $entry = Entry::query()->find($id);

                if ($entry !== null && ! $entry->isValidated()) {
                    $this->validate($entry, $userId);
                    $count++;
                }
            }

            return $count;
        });
    }

    /**
     * Contre-passation: a validated entry with the debits and credits swapped,
     * dated $date, linked to the entry it cancels. One reversal per entry.
     *
     * @param  ?array{0: string, 1: string, 2: string}  $source
     *
     * @throws AccountingException
     */
    public function reverse(Entry $entry, Carbon $date, ?int $userId, ?array $source = null, ?string $label = null): Entry
    {
        return DB::transaction(function () use ($entry, $date, $userId, $source, $label): Entry {
            $locked = Entry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isValidated()) {
                throw new AccountingException(AccountingException::NOT_VALIDATED);
            }

            if ($locked->reverses_entry_id !== null) {
                throw new AccountingException(AccountingException::NOT_REVERSIBLE);
            }

            if (Entry::query()->where('reverses_entry_id', $locked->id)->exists()) {
                throw new AccountingException(AccountingException::ALREADY_REVERSED);
            }

            $locked->load(['journal', 'fiscalYear']);

            $lines = $locked->lines()->get()->map(fn ($line): array => [
                'account' => (int) $line->account_id,
                'debit' => $line->credit,
                'credit' => $line->debit,
                'label' => $line->label,
                'third_party' => $line->third_party,
            ])->all();

            return $this->create([
                'journal' => $locked->journal,
                'date' => $date,
                'label' => $label ?? 'Contre-passation : '.$locked->label,
                'piece_ref' => $locked->piece_ref ?? $locked->reference(),
                'currency' => $locked->currency,
                'source' => $source,
                'reverses_entry_id' => $locked->id,
            ], $lines, $userId, true);
        });
    }

    /**
     * @throws AccountingException
     */
    private function assertBalanced(Entry $entry): void
    {
        $totals = DB::table('accounting_entry_lines')->where('entry_id', $entry->id)
            ->selectRaw('count(*) as lines, coalesce(sum(debit), 0) as debit, coalesce(sum(credit), 0) as credit')->first();

        if ($totals === null || (int) $totals->lines < 2) {
            throw new AccountingException(AccountingException::INVALID_ENTRY);
        }

        if ((int) $totals->debit !== (int) $totals->credit) {
            throw new AccountingException(AccountingException::UNBALANCED);
        }
    }

    private function nextNumber(int $journalId, int $fiscalYearId): int
    {
        $key = ['journal_id' => $journalId, 'fiscal_year_id' => $fiscalYearId];

        DB::table('accounting_sequences')->insertOrIgnore($key + ['last_number' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $row = DB::table('accounting_sequences')->where($key)->lockForUpdate()->first();
        $next = (int) ($row->last_number ?? 0) + 1;

        DB::table('accounting_sequences')->where($key)->update(['last_number' => $next, 'updated_at' => now()]);

        return $next;
    }

    /**
     * Resolves the accounts and checks the amounts and the balance.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     *
     * @throws AccountingException
     */
    private function checkedLines(array $lines, string $currency): array
    {
        if (count($lines) < 2) {
            throw new AccountingException(AccountingException::INVALID_ENTRY);
        }

        $ids = [];
        $numbers = [];

        foreach ($lines as $line) {
            $account = $line['account'] ?? null;

            if ($account instanceof Account) {
                $ids[] = $account->id;
            } elseif (is_int($account)) {
                $ids[] = $account;
            } else {
                $numbers[] = (string) $account;
            }
        }

        $accounts = Account::query()->whereIn('id', $ids)->orWhereIn('number', $numbers)->get();
        $debit = 0;
        $credit = 0;
        $rows = [];

        foreach ($lines as $index => $line) {
            $ref = $line['account'] ?? null;
            $account = $accounts->first(fn (Account $a): bool => $ref instanceof Account ? $a->id === $ref->id : (is_int($ref) ? $a->id === $ref : $a->number === (string) $ref));

            if ($account === null || ! $account->active || $account->type === 'heading') {
                throw new AccountingException(AccountingException::INVALID_ACCOUNT, (string) $ref);
            }

            $d = $line['debit'] ?? 0;
            $c = $line['credit'] ?? 0;

            if (! is_int($d) || ! is_int($c) || $d < 0 || $c < 0 || ($d > 0) === ($c > 0)) {
                throw new AccountingException(AccountingException::INVALID_ENTRY);
            }

            $debit += $d;
            $credit += $c;
            $label = isset($line['label']) && $line['label'] !== '' ? (string) $line['label'] : null;
            $third = isset($line['third_party']) && $line['third_party'] !== '' ? (string) $line['third_party'] : null;

            $rows[] = [
                'line_no' => $index + 1,
                'account_id' => $account->id,
                'label' => $label,
                'debit' => $d,
                'credit' => $c,
                'currency' => $currency,
                'third_party' => $third,
            ];
        }

        if ($debit !== $credit) {
            throw new AccountingException(AccountingException::UNBALANCED);
        }

        return $rows;
    }
}
