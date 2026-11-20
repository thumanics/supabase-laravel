<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Services\Payments\PaymentMoney;

/**
 * Integer minor units to text and back. No float is ever used for an amount:
 * a value read from a module record (JSON number) is turned into text with the
 * decimals of the currency, then into minor units.
 */
final class AccountingMoney
{
    /**
     * "1250" for XOF, "12,50" with the decimal separator "," for EUR. Negative
     * amounts keep their sign.
     */
    public static function format(int $minor, string $currency, string $decimal = '.'): string
    {
        $exponent = PaymentMoney::exponent($currency);
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);

        if ($exponent === 0) {
            return $sign.$abs;
        }

        $divisor = 10 ** $exponent;

        return $sign.intdiv($abs, $divisor).$decimal.str_pad((string) ($abs % $divisor), $exponent, '0', STR_PAD_LEFT);
    }

    /**
     * Minor units of a number typed in a module record, null when it is not a
     * positive plain number. A float is rounded to the decimals of the currency.
     */
    public static function fromRecordValue(mixed $value, string $currency): ?int
    {
        if (is_float($value)) {
            $exponent = PaymentMoney::exponent($currency);
            $value = number_format(round($value, $exponent), $exponent, '.', '');
        } elseif (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = str_replace([' ', ','], ['', '.'], trim($value));
        $minor = PaymentMoney::toMinor($value, $currency);

        return $minor !== null && $minor > 0 ? $minor : null;
    }
}
