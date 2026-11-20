<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Models\Accounting\Entry;
use App\Models\Accounting\FiscalYear;
use App\Models\Accounting\Period;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fiscal years (calendar year by default, `fiscal_start_month` to change it)
 * and their twelve monthly periods, created the first time a date needs them.
 * Closing a period validates its drafts and forbids new entries in it.
 */
class FiscalCalendar
{
    public function __construct(private readonly AccountingSettings $settings) {}

    /**
     * First day of the fiscal year a date belongs to.
     */
    public function yearStart(Carbon $date): Carbon
    {
        $month = $this->settings->startMonth();
        $year = $date->month >= $month ? $date->year : $date->year - 1;

        return Carbon::create($year, $month, 1)->startOfDay();
    }

    public function fiscalYearFor(Carbon $date): FiscalYear
    {
        $start = $this->yearStart($date);

        $existing = FiscalYear::query()->whereDate('starts_on', $start->toDateString())->first();

        if ($existing !== null) {
            return $existing;
        }

        DB::transaction(function () use ($start): void {
            $inserted = DB::table('accounting_fiscal_years')->insertOrIgnore([
                'year' => $start->year,
                'starts_on' => $start->toDateString(),
                'ends_on' => $start->copy()->addYear()->subDay()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                return;
            }

            $yearId = (int) DB::table('accounting_fiscal_years')->where('starts_on', $start->toDateString())->value('id');

            for ($i = 0; $i < 12; $i++) {
                $first = $start->copy()->addMonthsNoOverflow($i)->startOfMonth();
                DB::table('accounting_periods')->insert([
                    'fiscal_year_id' => $yearId,
                    'number' => $i + 1,
                    'starts_on' => $first->toDateString(),
                    'ends_on' => $first->copy()->endOfMonth()->toDateString(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return FiscalYear::query()->whereDate('starts_on', $start->toDateString())->firstOrFail();
    }

    public function periodFor(Carbon $date): Period
    {
        $year = $this->fiscalYearFor($date);

        return Period::query()->where('fiscal_year_id', $year->id)
            ->whereDate('starts_on', '<=', $date->toDateString())
            ->whereDate('ends_on', '>=', $date->toDateString())
            ->firstOrFail();
    }

    public function isClosed(Carbon $date): bool
    {
        return $this->periodFor($date)->isClosed();
    }

    /**
     * The date an automatic entry takes: the wanted one, or today when its
     * period is closed.
     *
     * @throws AccountingException when today's period is closed as well
     */
    public function postingDate(Carbon $wanted): Carbon
    {
        $wanted = $wanted->copy()->startOfDay();

        if (! $this->isClosed($wanted)) {
            return $wanted;
        }

        $today = Carbon::today();

        if ($this->isClosed($today)) {
            throw new AccountingException(AccountingException::PERIOD_CLOSED);
        }

        return $today;
    }

    /**
     * Validates the drafts of the period (they all balance: the database
     * refuses the others), then closes it. A closed period is not reopened.
     *
     * @return int the number of entries validated
     *
     * @throws AccountingException
     */
    public function close(Period $period, ?int $userId): int
    {
        return DB::transaction(function () use ($period, $userId): int {
            $locked = Period::query()->whereKey($period->id)->lockForUpdate()->firstOrFail();

            if ($locked->isClosed()) {
                return 0;
            }

            $drafts = Entry::query()->where('status', Entry::DRAFT)
                ->whereDate('entry_date', '>=', $locked->starts_on->toDateString())
                ->whereDate('entry_date', '<=', $locked->ends_on->toDateString())
                ->orderBy('entry_date')->orderBy('id')->pluck('id')->all();

            $count = app(EntryService::class)->validateMany($drafts, $userId);

            $locked->forceFill(['closed_at' => now(), 'closed_by' => $userId])->save();

            return $count;
        });
    }
}
