<?php

declare(strict_types=1);

namespace App\Services\Payments;

/**
 * Integer minor units only. The exponent is the number of decimals of the
 * currency: XOF, XAF and GNF have none, GHS and EUR have two.
 */
final class PaymentMoney
{
    /** @var array<string, int> */
    public const EXPONENTS = ['XOF' => 0, 'XAF' => 0, 'GNF' => 0, 'GHS' => 2, 'EUR' => 2];

    public static function known(string $currency): bool
    {
        return array_key_exists($currency, self::EXPONENTS);
    }

    public static function exponent(string $currency): int
    {
        return self::EXPONENTS[$currency] ?? 2;
    }

    /**
     * Minor units of a limit given in major units.
     */
    public static function fromMajor(int $major, string $currency): int
    {
        return $major * (10 ** self::exponent($currency));
    }

    /**
     * The amount as the providers want it: major units, decimals only when the
     * currency has some ("1000", "12.50").
     */
    public static function toMajorString(int $minor, string $currency): string
    {
        $exponent = self::exponent($currency);

        if ($exponent === 0) {
            return (string) $minor;
        }

        $divisor = 10 ** $exponent;

        return intdiv($minor, $divisor).'.'.str_pad((string) ($minor % $divisor), $exponent, '0', STR_PAD_LEFT);
    }

    /**
     * Minor units of an amount a provider wrote in major units ("1000", "12.5").
     * Null when it is not a plain decimal number.
     */
    public static function toMinor(mixed $major, string $currency): ?int
    {
        if (! is_string($major) && ! is_int($major) && ! is_float($major)) {
            return null;
        }

        $text = trim((string) $major);

        if (! preg_match('/^(\d{1,15})(?:\.(\d{1,6}))?$/', $text, $m)) {
            return null;
        }

        $exponent = self::exponent($currency);
        $fraction = substr(str_pad($m[2] ?? '', $exponent, '0'), 0, $exponent);

        return (int) $m[1] * (10 ** $exponent) + ($exponent > 0 ? (int) $fraction : 0);
    }

    public static function format(int $minor, string $currency): string
    {
        return self::toMajorString($minor, $currency).' '.$currency;
    }
}
