<?php

namespace SupabaseLaravel\Rls\Support;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/**
 * Role-level timeouts (`rls.role_timeouts`), Supabase style: `anon` 3s,
 * `authenticated` 8s, `service_role` left alone.
 *
 * PostgreSQL applies `ALTER ROLE ... SET` at login only, never on
 * `SET ROLE`: the migration and the project provisioner record them on the
 * roles (for the tools that log in as them), and the `rls` middleware sets
 * them again, transaction-local, when it switches role. A closed list of
 * settings and a strict value format, because DDL cannot bind parameters.
 */
final class RoleSettings
{
    /** The settings a role may carry. */
    public const NAMES = ['statement_timeout', 'idle_in_transaction_session_timeout', 'lock_timeout'];

    /** The role keys of `rls.roles`. */
    public const KEYS = ['anon', 'authenticated', 'service'];

    /**
     * The settings of a role key ('anon', 'authenticated' or 'service'):
     * name => value ('3s', '8000ms', '0'). Unset or empty values are left out.
     *
     * @return array<string, string>
     *
     * @throws InvalidArgumentException when a value is not a duration
     */
    public static function of(Repository $config, string $key): array
    {
        $configured = $config->get("rls.role_timeouts.{$key}", []);
        $settings = [];

        foreach (is_array($configured) ? $configured : [] as $name => $value) {
            if (! in_array($name, self::NAMES, true) || $value === null || $value === '' || $value === false) {
                continue;
            }

            $settings[$name] = self::duration($name, $value);
        }

        return $settings;
    }

    /**
     * The role key of a configured role name, or null.
     */
    public static function keyOf(Repository $config, string $role): ?string
    {
        foreach (self::KEYS as $key) {
            if ($config->get("rls.roles.{$key}") === $role) {
                return $key;
            }
        }

        return null;
    }

    /**
     * `3s`, `250ms`, `1min`, `0`... or an integer (milliseconds).
     *
     * @throws InvalidArgumentException
     */
    public static function duration(string $name, mixed $value): string
    {
        if (is_int($value) && $value >= 0) {
            return $value.'ms';
        }

        if (is_string($value) && preg_match('/\A[0-9]{1,9}(us|ms|s|min|h|d)?\z/', trim($value)) === 1) {
            return trim($value);
        }

        throw new InvalidArgumentException("Invalid value for rls.role_timeouts [{$name}]: a duration such as '3s' or '8000ms' is expected.");
    }
}
