<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Support;

/**
 * Shape of the `arguments` of a scheduled job: at most 50 named entries,
 * each name an option (`--days`) or an argument (`label`) identifier, each
 * value a scalar or a list of scalars. Checked by the API when a job is
 * written and by the runner again right before every execution: a row
 * written outside the API (SQL, a stale column) never reaches a command or
 * a job constructor with anything else.
 */
final class JobArguments
{
    public const MAX = 50;

    private const NAME = '/^(--)?[a-zA-Z][a-zA-Z0-9_-]*$/';

    /**
     * Violations of the shape, one message per argument (empty when valid).
     *
     * @return list<string>
     */
    public static function violations(mixed $arguments): array
    {
        if ($arguments === null) {
            return [];
        }

        if (! is_array($arguments)) {
            return ['The arguments must be an object of named values.'];
        }

        if (count($arguments) > self::MAX) {
            return ['The arguments may not have more than '.self::MAX.' entries.'];
        }

        $violations = [];

        foreach ($arguments as $name => $value) {
            $violation = self::violation((string) $name, $value);

            if ($violation !== null) {
                $violations[] = $violation;
            }
        }

        return $violations;
    }

    /**
     * Violation of one named argument, null when it is valid.
     */
    public static function violation(string $name, mixed $value): ?string
    {
        if (preg_match(self::NAME, $name) !== 1) {
            return "The argument name \"{$name}\" is invalid.";
        }

        if (self::isScalar($value)) {
            return null;
        }

        if (is_array($value) && array_is_list($value) && array_filter($value, static fn (mixed $item): bool => ! self::isScalar($item)) === []) {
            return null;
        }

        return "The argument \"{$name}\" must be a scalar or a list of scalars.";
    }

    private static function isScalar(mixed $value): bool
    {
        return $value === null || is_scalar($value);
    }
}
