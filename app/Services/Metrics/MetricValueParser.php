<?php

namespace App\Services\Metrics;

use DateTimeImmutable;

/**
 * Turns the two ambiguous cells of an operator spreadsheet — a date and a
 * number — into something the database will accept, or into null so the row can
 * be rejected with a precise message.
 */
class MetricValueParser
{
    /**
     * Characters spreadsheets use as a thousands separator, plus the Swiss
     * apostrophe. Removed before any decimal-separator reasoning.
     */
    private const SPACERS = [' ', "\u{00A0}", "\u{202F}", "\u{2009}", "\u{2007}", "'", "\u{2019}"];

    /**
     * Accepts `1234.56`, `1 234,56`, `1,234.56`, `1.234,56` and `-12`.
     *
     * When a single comma is the only separator it is read as a DECIMAL point
     * (`1,5` -> 1.5), which is the European convention this platform's
     * operators use. `1,234` therefore reads as 1.234, not 1234: a file that
     * means thousands must group with spaces or use a dot as well.
     */
    public static function number(?string $raw): ?float
    {
        $value = trim((string) $raw);

        if ($value === '') {
            return null;
        }

        $value = str_replace(self::SPACERS, '', $value);

        $commas = substr_count($value, ',');
        $dots = substr_count($value, '.');

        if ($commas > 0 && $dots > 0) {
            $decimal = strrpos($value, ',') > strrpos($value, '.') ? ',' : '.';
            $value = str_replace($decimal === ',' ? '.' : ',', '', $value);
            $value = str_replace($decimal, '.', $value);
        } elseif ($commas === 1) {
            $value = str_replace(',', '.', $value);
        } elseif ($commas > 1) {
            $value = str_replace(',', '', $value);
        } elseif ($dots > 1) {
            $value = str_replace('.', '', $value);
        }

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Tries every format declared in config('assets.import.date_formats') and
     * returns a `Y-m-d` string, or null when none matches exactly. The leading
     * `!` resets the unparsed fields so a date never inherits "now", and the
     * warning count rejects loose matches such as `2026-13-45`.
     */
    public static function date(?string $raw): ?string
    {
        $value = trim((string) $raw);

        if ($value === '') {
            return null;
        }

        foreach ((array) config('assets.import.date_formats', ['Y-m-d']) as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value);

            if ($date === false) {
                continue;
            }

            $errors = DateTimeImmutable::getLastErrors();

            if ($errors !== false && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
                continue;
            }

            return $date->format('Y-m-d');
        }

        return null;
    }
}
