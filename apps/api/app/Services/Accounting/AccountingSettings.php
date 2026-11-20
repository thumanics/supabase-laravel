<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use Illuminate\Support\Facades\DB;

/**
 * The accounting settings (table accounting_settings, JSON text per key):
 * first month of the fiscal year, default currency, CSV format and the
 * mapping of the payments.
 */
class AccountingSettings
{
    public const SEPARATORS = [';', ',', "\t", '|'];

    public const DECIMALS = [',', '.'];

    public const DATE_FORMATS = ['d/m/Y', 'Y-m-d', 'Ymd'];

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'fiscal_start_month' => 1,
            'default_currency' => 'XOF',
            'csv_separator' => ';',
            'csv_decimal' => ',',
            'csv_date_format' => 'd/m/Y',
            'payments' => [
                'enabled' => true,
                'journal' => 'MM',
                'credit_account' => '411',
                'fee_account' => '631',
                'treasury' => ['wave' => '5511', 'orange_money' => '5512', 'mtn_momo' => '5513'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $values = self::defaults();

        foreach (DB::table('accounting_settings')->pluck('value', 'key') as $key => $raw) {
            if (array_key_exists($key, $values) && is_string($raw)) {
                $decoded = json_decode($raw, true);
                $values[$key] = is_array($values[$key]) && is_array($decoded) ? array_replace_recursive($values[$key], $decoded) : ($decoded ?? $values[$key]);
            }
        }

        return $this->cache = $values;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): void
    {
        foreach ($values as $key => $value) {
            if (! array_key_exists($key, self::defaults())) {
                continue;
            }

            DB::table('accounting_settings')->upsert(
                [['key' => $key, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]],
                ['key'],
                ['value', 'updated_at'],
            );
        }

        $this->cache = null;
    }

    public function startMonth(): int
    {
        return max(1, min(12, (int) $this->get('fiscal_start_month')));
    }

    public function currency(): string
    {
        return (string) $this->get('default_currency');
    }
}
