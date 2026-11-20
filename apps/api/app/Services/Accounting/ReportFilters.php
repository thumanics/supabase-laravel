<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use Illuminate\Support\Carbon;

/**
 * The filters of a statement: a period (dates included), a journal, one
 * currency (amounts of two currencies are never added) and whether the drafts
 * are part of it (never by default: a statement is made of validated entries).
 */
final class ReportFilters
{
    public function __construct(
        public readonly ?Carbon $from,
        public readonly ?Carbon $to,
        public readonly ?string $journal,
        public readonly string $currency,
        public readonly bool $includeDrafts = false,
    ) {}

    /**
     * @param  array<string, mixed>  $input  validated request input
     */
    public static function fromArray(array $input, string $defaultCurrency): self
    {
        return new self(
            isset($input['from']) && $input['from'] !== '' ? Carbon::parse((string) $input['from'])->startOfDay() : null,
            isset($input['to']) && $input['to'] !== '' ? Carbon::parse((string) $input['to'])->startOfDay() : null,
            isset($input['journal']) && $input['journal'] !== '' ? (string) $input['journal'] : null,
            isset($input['currency']) && $input['currency'] !== '' ? strtoupper((string) $input['currency']) : $defaultCurrency,
            filter_var($input['include_drafts'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from?->toDateString(),
            'to' => $this->to?->toDateString(),
            'journal' => $this->journal,
            'currency' => $this->currency,
            'include_drafts' => $this->includeDrafts,
        ];
    }
}
