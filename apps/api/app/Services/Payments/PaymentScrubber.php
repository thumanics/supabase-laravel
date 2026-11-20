<?php

declare(strict_types=1);

namespace App\Services\Payments;

/**
 * Whatever comes from a provider (a status word, an error message) is cleaned
 * before it is stored or returned: numbers that look like a phone number and
 * long opaque strings (tokens, keys) are replaced.
 */
final class PaymentScrubber
{
    public static function text(?string $text, int $max = 200): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);
        $text = (string) preg_replace('/\+?\d[\d\s().-]{5,}\d/u', '[number]', $text);
        $text = (string) preg_replace('/[A-Za-z0-9_\-.=+\/]{24,}/', '[token]', $text);

        return mb_substr(trim($text), 0, $max);
    }

    /**
     * Cuts a text to `$chars` characters, then to at most four bytes per
     * character without splitting one: whatever the column or the database
     * encoding counts, the text fits.
     */
    public static function clip(?string $text, int $chars): ?string
    {
        if ($text === null) {
            return null;
        }

        return mb_strcut(mb_substr($text, 0, $chars, 'UTF-8'), 0, $chars * 4, 'UTF-8');
    }

    /**
     * A status word of a provider: letters, digits and a few separators.
     */
    public static function status(mixed $status): ?string
    {
        if (! is_string($status) && ! is_int($status)) {
            return null;
        }

        $clean = substr((string) preg_replace('/[^A-Za-z0-9_.\- ]/', '', (string) $status), 0, 64);

        return $clean === '' ? null : $clean;
    }

    public static function maskPhone(string $phone): string
    {
        $length = strlen($phone);

        if ($length <= 6) {
            return str_repeat('*', $length);
        }

        return substr($phone, 0, 3).str_repeat('*', $length - 5).substr($phone, -2);
    }
}
