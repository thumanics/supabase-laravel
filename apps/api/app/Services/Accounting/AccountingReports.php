<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The statements: journal général, grand livre, balance générale and the
 * import-oriented "écritures" file. Each one is a definition (title, headers,
 * which columns are amounts or dates) and a generator of rows read from the
 * database one at a time (a cursor), so a large export never sits in memory.
 * Amounts are integers (minor units) up to the writer, which formats them.
 *
 * A row is ['cells' => list<scalar|null>, 'style' => normal|total|opening|class].
 * The generator RETURNS the grand total row, when the statement has one.
 *
 * @phpstan-type Definition array{id: string, title: string, headers: list<string>, money: list<int>, dates: list<int>, rows: Generator, fec?: bool}
 */
class AccountingReports
{
    public const JOURNAL = 'journal';

    public const LEDGER = 'ledger';

    public const BALANCE = 'balance';

    public const ENTRIES = 'entries';

    public const ALL = [self::JOURNAL, self::LEDGER, self::BALANCE, self::ENTRIES];

    public function __construct(private readonly FiscalCalendar $calendar) {}

    /**
     * @return Definition
     */
    public function definition(string $report, ReportFilters $f): array
    {
        return match ($report) {
            self::JOURNAL => [
                'id' => $report,
                'title' => 'Journal général',
                'headers' => ['Journal', 'N° de pièce', 'Date', 'Compte', 'Libellé du compte', 'Libellé', 'Référence', 'Débit', 'Crédit'],
                'money' => [7, 8],
                'dates' => [2],
                'rows' => $this->journal($f),
            ],
            self::LEDGER => [
                'id' => $report,
                'title' => 'Grand livre par compte',
                'headers' => ['Compte', 'Libellé du compte', 'Date', 'Journal', 'N° de pièce', 'Libellé', 'Débit', 'Crédit', 'Solde débiteur', 'Solde créditeur'],
                'money' => [6, 7, 8, 9],
                'dates' => [2],
                'rows' => $this->ledger($f),
            ],
            self::BALANCE => [
                'id' => $report,
                'title' => 'Balance générale',
                'headers' => ['Compte', 'Libellé du compte', 'Ouverture débit', 'Ouverture crédit', 'Mouvements débit', 'Mouvements crédit', 'Clôture débit', 'Clôture crédit'],
                'money' => [2, 3, 4, 5, 6, 7],
                'dates' => [],
                'rows' => $this->balanceRows($f),
            ],
            self::ENTRIES => [
                'id' => $report,
                'title' => 'Écritures comptables',
                'headers' => ['JournalCode', 'JournalLib', 'EcritureNum', 'EcritureDate', 'CompteNum', 'CompteLib', 'PieceRef', 'PieceDate', 'EcritureLib', 'Debit', 'Credit', 'Devise'],
                'money' => [9, 10],
                'dates' => [3, 7],
                'rows' => $this->entries($f),
                'fec' => true,
            ],
            default => throw new \InvalidArgumentException('Unknown statement.'),
        };
    }

    /**
     * The balance as numbers: per account, per class and in total.
     *
     * @return array{accounts: list<array<string, mixed>>, classes: array<int, array<string, int>>, total: array<string, int>}
     */
    public function balance(ReportFilters $f): array
    {
        $from = $f->from?->toDateString();
        $to = $f->to?->toDateString();
        $fiscalStart = $f->from !== null ? $this->calendar->yearStart($f->from)->toDateString() : null;

        $query = $this->base($f, false);

        $bindings = [];
        $select = ['a.number', 'a.label', 'a.class'];

        if ($from === null) {
            $select[] = DB::raw('0 as od');
            $select[] = DB::raw('0 as oc');
            $select[] = DB::raw('0 as pd');
            $select[] = DB::raw('0 as pc');
        } else {
            $select[] = DB::raw('sum(case when e.entry_date < ? and (a.class <= 5 or e.entry_date >= ?) then l.debit else 0 end) as od');
            $select[] = DB::raw('sum(case when e.entry_date < ? and (a.class <= 5 or e.entry_date >= ?) then l.credit else 0 end) as oc');
            $select[] = DB::raw('sum(case when e.entry_date < ? and a.class >= 6 and e.entry_date < ? then l.debit else 0 end) as pd');
            $select[] = DB::raw('sum(case when e.entry_date < ? and a.class >= 6 and e.entry_date < ? then l.credit else 0 end) as pc');
            $bindings = [$from, $fiscalStart, $from, $fiscalStart, $from, $fiscalStart, $from, $fiscalStart];
        }

        $select[] = DB::raw('sum(case when '.($from !== null ? 'e.entry_date >= ?' : 'true').' then l.debit else 0 end) as md');
        $select[] = DB::raw('sum(case when '.($from !== null ? 'e.entry_date >= ?' : 'true').' then l.credit else 0 end) as mc');

        if ($from !== null) {
            $bindings[] = $from;
            $bindings[] = $from;
        }

        $rows = $query->when($to !== null, fn (Builder $q) => $q->where('e.entry_date', '<=', $to))
            ->groupBy('a.number', 'a.label', 'a.class')->orderBy('a.number')
            ->select($select)->addBinding($bindings, 'select')->get();

        $accounts = [];
        $priorDebit = 0;
        $priorCredit = 0;

        foreach ($rows as $row) {
            $priorDebit += (int) $row->pd;
            $priorCredit += (int) $row->pc;
            $accounts[$row->number] = [
                'number' => (string) $row->number,
                'label' => (string) $row->label,
                'class' => (int) $row->class,
                'od' => (int) $row->od, 'oc' => (int) $row->oc,
                'md' => (int) $row->md, 'mc' => (int) $row->mc,
            ];
        }

        if ($priorDebit !== $priorCredit) {
            $result = $accounts['13'] ?? ['number' => '13', 'label' => 'Résultat net des exercices antérieurs', 'class' => 1, 'od' => 0, 'oc' => 0, 'md' => 0, 'mc' => 0];
            $result['od'] += max(0, $priorDebit - $priorCredit);
            $result['oc'] += max(0, $priorCredit - $priorDebit);
            $accounts['13'] = $result;
        }

        ksort($accounts, SORT_STRING);

        $classes = [];
        $total = $this->zero();
        $list = [];

        foreach ($accounts as $account) {
            $od = $account['od'];
            $oc = $account['oc'];
            [$od, $oc] = [max(0, $od - $oc), max(0, $oc - $od)];
            $net = $od - $oc + $account['md'] - $account['mc'];
            $account['od'] = $od;
            $account['oc'] = $oc;
            $account['cd'] = max(0, $net);
            $account['cc'] = max(0, -$net);

            if ($od === 0 && $oc === 0 && $account['md'] === 0 && $account['mc'] === 0) {
                continue;
            }

            $classes[$account['class']] ??= $this->zero();

            foreach (['od', 'oc', 'md', 'mc', 'cd', 'cc'] as $key) {
                $classes[$account['class']][$key] += $account[$key];
                $total[$key] += $account[$key];
            }

            $list[] = $account;
        }

        ksort($classes);

        return ['accounts' => $list, 'classes' => $classes, 'total' => $total];
    }

    /**
     * @return Generator<int, array{cells: list<mixed>, style: string}, mixed, ?list<mixed>>
     */
    private function balanceRows(ReportFilters $f): Generator
    {
        $balance = $this->balance($f);
        $current = null;

        $classRow = function (int $class) use ($balance): array {
            $t = $balance['classes'][$class];

            return ['cells' => ['Classe '.$class, 'Total de la classe '.$class, $t['od'], $t['oc'], $t['md'], $t['mc'], $t['cd'], $t['cc']], 'style' => 'class'];
        };

        foreach ($balance['accounts'] as $a) {
            if ($current !== null && $current !== $a['class']) {
                yield $classRow($current);
            }

            $current = $a['class'];

            yield ['cells' => [$a['number'], $a['label'], $a['od'], $a['oc'], $a['md'], $a['mc'], $a['cd'], $a['cc']], 'style' => 'normal'];
        }

        if ($current !== null) {
            yield $classRow($current);
        }

        $t = $balance['total'];

        return ['', 'Total général', $t['od'], $t['oc'], $t['md'], $t['mc'], $t['cd'], $t['cc']];
    }

    /**
     * @return Generator<int, array{cells: list<mixed>, style: string}, mixed, ?list<mixed>>
     */
    private function journal(ReportFilters $f): Generator
    {
        $debit = 0;
        $credit = 0;

        $query = $this->base($f, true)
            ->select(['j.code as journal', 'e.number', 'e.status', 'y.year', 'e.entry_date', 'e.piece_ref', 'e.label as entry_label', 'a.number as account', 'a.label as account_label', 'l.label as line_label', 'l.debit', 'l.credit'])
            ->orderBy('j.code')->orderBy('e.entry_date')->orderByRaw('e.number asc nulls last')->orderBy('e.id')->orderBy('l.line_no');

        foreach ($query->cursor() as $row) {
            $debit += (int) $row->debit;
            $credit += (int) $row->credit;

            yield ['cells' => [
                $row->journal, $this->pieceNumber($row), $row->entry_date, $row->account, $row->account_label,
                $row->line_label ?? $row->entry_label, $row->piece_ref, (int) $row->debit, (int) $row->credit,
            ], 'style' => 'normal'];
        }

        return ['', '', '', '', '', 'Total', '', $debit, $credit];
    }

    /**
     * @return Generator<int, array{cells: list<mixed>, style: string}, mixed, ?list<mixed>>
     */
    private function ledger(ReportFilters $f): Generator
    {
        $balance = $this->balance($f);
        $openings = [];

        foreach ($balance['accounts'] as $a) {
            $openings[$a['number']] = $a;
        }

        $grandDebit = 0;
        $grandCredit = 0;

        foreach ($openings as $key => $account) {
            $number = (string) $key;
            $running = $account['od'] - $account['oc'];

            if ($f->from !== null && ($account['od'] !== 0 || $account['oc'] !== 0)) {
                yield ['cells' => [$number, $account['label'], $f->from->toDateString(), '', '', 'Solde d’ouverture', $account['od'], $account['oc'], max(0, $running), max(0, -$running)], 'style' => 'opening'];
            }

            $debit = 0;
            $credit = 0;

            $lines = $this->base($f, true)->where('a.number', (string) $number)
                ->when($f->from !== null, fn (Builder $q) => $q->where('e.entry_date', '>=', $f->from?->toDateString()))
                ->when($f->to !== null, fn (Builder $q) => $q->where('e.entry_date', '<=', $f->to?->toDateString()))
                ->select(['j.code as journal', 'e.number', 'e.status', 'y.year', 'e.entry_date', 'e.label as entry_label', 'l.label as line_label', 'l.debit', 'l.credit'])
                ->orderBy('e.entry_date')->orderBy('e.id')->orderBy('l.line_no');

            foreach ($lines->cursor() as $row) {
                $running += (int) $row->debit - (int) $row->credit;
                $debit += (int) $row->debit;
                $credit += (int) $row->credit;

                yield ['cells' => [
                    $number, $account['label'], $row->entry_date, $row->journal, $this->pieceNumber($row), $row->line_label ?? $row->entry_label,
                    (int) $row->debit, (int) $row->credit, max(0, $running), max(0, -$running),
                ], 'style' => 'normal'];
            }

            $grandDebit += $account['od'] + $debit;
            $grandCredit += $account['oc'] + $credit;

            yield ['cells' => [$number, 'Total du compte '.$number, '', '', '', '', $account['od'] + $debit, $account['oc'] + $credit, max(0, $running), max(0, -$running)], 'style' => 'total'];
        }

        return ['', 'Total général', '', '', '', '', $grandDebit, $grandCredit, '', ''];
    }

    /**
     * One line per entry line, in the layout of the French FEC (dates as
     * YYYYMMDD, JournalCode;JournalLib;EcritureNum;EcritureDate;CompteNum;...).
     *
     * @return Generator<int, array{cells: list<mixed>, style: string}, mixed, ?list<mixed>>
     */
    private function entries(ReportFilters $f): Generator
    {
        $query = $this->base($f, true)
            ->select(['j.code as journal', 'j.label as journal_label', 'e.number', 'e.entry_date', 'e.piece_ref', 'e.label as entry_label', 'e.id as entry_id', 'a.number as account', 'a.label as account_label', 'l.label as line_label', 'l.debit', 'l.credit', 'l.currency'])
            ->orderBy('j.code')->orderBy('e.entry_date')->orderByRaw('e.number asc nulls last')->orderBy('e.id')->orderBy('l.line_no');

        foreach ($query->cursor() as $row) {
            yield ['cells' => [
                $row->journal, $row->journal_label, $row->number === null ? '' : (string) $row->number, $row->entry_date, $row->account, $row->account_label,
                $row->piece_ref ?? $row->journal.'-'.($row->number ?? 'B'.$row->entry_id), $row->entry_date, $row->line_label ?? $row->entry_label,
                (int) $row->debit, (int) $row->credit, $row->currency,
            ], 'style' => 'normal'];
        }

        return null;
    }

    private function pieceNumber(object $row): string
    {
        return $row->number === null ? '' : sprintf('%s-%d-%06d', $row->journal, $row->year, $row->number);
    }

    /**
     * Entries of the period, journal and currency of the filters. $range
     * applies the dates (the balance applies its own).
     */
    private function base(ReportFilters $f, bool $range): Builder
    {
        $query = DB::table('accounting_entry_lines as l')
            ->join('accounting_entries as e', 'e.id', '=', 'l.entry_id')
            ->join('accounting_accounts as a', 'a.id', '=', 'l.account_id')
            ->join('accounting_journals as j', 'j.id', '=', 'e.journal_id')
            ->join('accounting_fiscal_years as y', 'y.id', '=', 'e.fiscal_year_id')
            ->where('l.currency', $f->currency);

        if (! $f->includeDrafts) {
            $query->where('e.status', 'validated');
        }

        if ($f->journal !== null) {
            $query->where('j.code', $f->journal);
        }

        if ($range) {
            $query->when($f->from !== null, fn (Builder $q) => $q->where('e.entry_date', '>=', $f->from?->toDateString()))
                ->when($f->to !== null, fn (Builder $q) => $q->where('e.entry_date', '<=', $f->to?->toDateString()));
        }

        return $query;
    }

    /**
     * @return array<string, int>
     */
    private function zero(): array
    {
        return ['od' => 0, 'oc' => 0, 'md' => 0, 'mc' => 0, 'cd' => 0, 'cc' => 0];
    }
}
