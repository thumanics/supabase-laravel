<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The bounds a report covers, and the French label it is titled with.
 *
 * Derivation rule for the non-custom periods: the caller supplies a
 * `reference_date` (today when it omits one) and the report covers the LAST
 * COMPLETE period before it — never the one in progress. A quarterly report
 * asked for on 2026-09-05 therefore covers Q2 2026 (2026-04-01 → 2026-06-30),
 * because a fund reports on a quarter that is finished, not on eleven weeks of
 * one that is not. `custom` takes its two bounds verbatim.
 */
final class ReportPeriod
{
    public const MONTH = 'month';

    public const QUARTER = 'quarter';

    public const YEAR = 'year';

    public const CUSTOM = 'custom';

    /**
     * @var array<int, string>
     */
    private const MONTH_NAMES = [
        1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin',
        'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre',
    ];

    public function __construct(
        public readonly string $type,
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
    ) {}

    /**
     * @param  string|null  $referenceDate  ignored when `$type` is `custom`
     * @param  string|null  $start  only read when `$type` is `custom`
     * @param  string|null  $end  only read when `$type` is `custom`
     */
    public static function derive(string $type, ?string $referenceDate = null, ?string $start = null, ?string $end = null): self
    {
        if ($type === self::CUSTOM) {
            if ($start === null || $end === null) {
                throw new InvalidArgumentException('A custom period needs both bounds.');
            }

            $from = CarbonImmutable::parse($start)->startOfDay();
            $to = CarbonImmutable::parse($end)->startOfDay();

            return new self(self::CUSTOM, $from, $to->lessThan($from) ? $from : $to);
        }

        $reference = $referenceDate !== null
            ? CarbonImmutable::parse($referenceDate)->startOfDay()
            : CarbonImmutable::now()->startOfDay();

        return match ($type) {
            self::MONTH => self::bounds(
                self::MONTH,
                $reference->startOfMonth()->subMonthNoOverflow(),
                fn (CarbonImmutable $d): CarbonImmutable => $d->endOfMonth(),
            ),
            self::QUARTER => self::bounds(
                self::QUARTER,
                $reference->firstOfQuarter()->subMonthsNoOverflow(3)->firstOfQuarter(),
                fn (CarbonImmutable $d): CarbonImmutable => $d->lastOfQuarter(),
            ),
            self::YEAR => self::bounds(
                self::YEAR,
                $reference->startOfYear()->subYearNoOverflow()->startOfYear(),
                fn (CarbonImmutable $d): CarbonImmutable => $d->endOfYear(),
            ),
            default => throw new InvalidArgumentException("Unknown report period [{$type}]."),
        };
    }

    /**
     * @param  callable(CarbonImmutable): CarbonImmutable  $closing
     */
    private static function bounds(string $type, CarbonImmutable $start, callable $closing): self
    {
        return new self($type, $start->startOfDay(), $closing($start)->startOfDay());
    }

    public function startDate(): string
    {
        return $this->start->format('Y-m-d');
    }

    public function endDate(): string
    {
        return $this->end->format('Y-m-d');
    }

    public function days(): int
    {
        return (int) $this->start->diffInDays($this->end) + 1;
    }

    public function isInTheFuture(): bool
    {
        return $this->end->greaterThan(CarbonImmutable::now()->startOfDay());
    }

    /**
     * French label, the app's reference language: « T2 2026 », « juin 2026 »,
     * « année 2025 », « du 01/01/2026 au 15/02/2026 ».
     */
    public function label(): string
    {
        return match ($this->type) {
            self::MONTH => self::MONTH_NAMES[$this->start->month].' '.$this->start->year,
            self::QUARTER => 'T'.$this->start->quarter.' '.$this->start->year,
            self::YEAR => 'année '.$this->start->year,
            default => 'du '.$this->start->format('d/m/Y').' au '.$this->end->format('d/m/Y'),
        };
    }

    public function kindLabel(): string
    {
        return match ($this->type) {
            self::MONTH => 'Rapport mensuel',
            self::QUARTER => 'Rapport trimestriel',
            self::YEAR => 'Rapport annuel',
            default => 'Rapport',
        };
    }

    public function defaultTitle(string $portfolioName): string
    {
        return $this->kindLabel().' — '.$portfolioName.' — '.$this->label();
    }

    /**
     * A filesystem-safe stem for the downloaded file.
     */
    public function fileStem(string $portfolioSlug): string
    {
        return 'rapport-'.$portfolioSlug.'-'.$this->startDate().'-'.$this->endDate();
    }
}
