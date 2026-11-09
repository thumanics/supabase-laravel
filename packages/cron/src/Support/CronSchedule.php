<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Support;

use Cron\CronExpression;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Cron expressions, through dragonmantank/cron-expression (the parser the
 * Laravel scheduler already uses): five fields, plus the @hourly, @daily...
 * aliases, like pg_cron (https://supabase.com/docs/guides/cron#schedule).
 */
final class CronSchedule
{
    public static function isValid(mixed $expression): bool
    {
        if (! is_string($expression) || trim($expression) === '') {
            return false;
        }

        return CronExpression::isValidExpression(trim($expression));
    }

    /**
     * Next run after `$from` (now by default), in UTC. null when the
     * expression is invalid.
     */
    public static function nextRun(string $expression, ?string $timezone = null, ?DateTimeInterface $from = null): ?Carbon
    {
        if (! self::isValid($expression)) {
            return null;
        }

        $zone = self::timezone($timezone);
        $from = Carbon::instance($from ?? Carbon::now())->setTimezone($zone);

        try {
            $next = (new CronExpression(trim($expression)))->getNextRunDate($from, 0, false, $zone->getName());
        } catch (InvalidArgumentException) {
            return null;
        }

        return Carbon::instance($next)->utc();
    }

    public static function isValidTimezone(mixed $timezone): bool
    {
        return is_string($timezone) && in_array($timezone, DateTimeZone::listIdentifiers(), true);
    }

    private static function timezone(?string $timezone): DateTimeZone
    {
        $name = $timezone ?: (string) config('cron.timezone', '') ?: (string) config('app.timezone', 'UTC');

        return new DateTimeZone($name);
    }
}
