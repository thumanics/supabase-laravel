<?php

namespace SupabaseLaravel\Auth\Support;

use InvalidArgumentException;

/**
 * Parser of the `ban_duration` strings of Supabase (Go durations: "30m",
 * "1h", "24h", "7d", "none") to a number of minutes. A plain integer is a
 * number of minutes.
 */
class BanDuration
{
    private const UNITS = ['m' => 1, 'h' => 60, 'd' => 1440, 'w' => 10080];

    /**
     * @return int|null minutes, or null for "none"
     */
    public static function toMinutes(string $duration): ?int
    {
        $duration = strtolower(trim($duration));

        if ($duration === 'none') {
            return null;
        }

        if (preg_match('/^(\d+)\s*([mhdw])?$/', $duration, $matches) !== 1) {
            throw new InvalidArgumentException('Unsupported ban duration.');
        }

        $minutes = (int) $matches[1] * self::UNITS[$matches[2] ?? 'm'];

        if ($minutes <= 0) {
            throw new InvalidArgumentException('The ban duration must be positive.');
        }

        return $minutes;
    }

    public static function isValid(string $duration): bool
    {
        try {
            self::toMinutes($duration);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
