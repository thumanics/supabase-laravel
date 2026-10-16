<?php

namespace SupabaseLaravel\Rls\Support;

use InvalidArgumentException;

/**
 * Identifier quoting for the DDL the package generates. Expressions passed to
 * policies (USING / WITH CHECK) are raw SQL by design and are never quoted.
 */
final class Sql
{
    /**
     * Quote a (possibly schema-qualified) identifier: notes -> "notes", auth.notes -> "auth"."notes".
     */
    public static function identifier(string $name): string
    {
        $parts = explode('.', $name);

        if (count($parts) > 2) {
            throw new InvalidArgumentException("Invalid identifier [{$name}].");
        }

        return implode('.', array_map(static function (string $part): string {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_$]*$/', $part) !== 1) {
                throw new InvalidArgumentException("Invalid SQL identifier [{$part}].");
            }

            return '"'.$part.'"';
        }, $parts));
    }

    /**
     * Quote a role for GRANT / TO clauses. `public` is a keyword and stays bare.
     */
    public static function role(string $role): string
    {
        return strtolower($role) === 'public' ? 'public' : self::identifier($role);
    }

    /**
     * @param  list<string>  $roles
     */
    public static function roles(array $roles): string
    {
        return implode(', ', array_map([self::class, 'role'], $roles));
    }

    /**
     * Validate a list of table privileges. A string key restricts the
     * privilege to columns: ['select', 'update' => ['first_name', 'email']]
     * gives `SELECT, UPDATE ("first_name", "email")`.
     *
     * @param  array<int|string, string|list<string>>  $privileges
     */
    public static function privileges(array $privileges): string
    {
        $normalized = [];

        foreach ($privileges as $key => $value) {
            if (is_int($key)) {
                if (! is_string($value)) {
                    throw new InvalidArgumentException('A table privilege must be a string.');
                }

                $normalized[] = self::privilege($value);

                continue;
            }

            $columns = array_map(static fn ($column) => self::identifier((string) $column), is_array($value) ? $value : [$value]);

            if ($columns === []) {
                throw new InvalidArgumentException("Column privilege [{$key}] needs at least one column.");
            }

            $normalized[] = self::privilege($key).' ('.implode(', ', $columns).')';
        }

        return implode(', ', $normalized);
    }

    private static function privilege(string $privilege): string
    {
        $allowed = ['select', 'insert', 'update', 'delete', 'truncate', 'references', 'trigger', 'all'];
        $privilege = strtolower(trim($privilege));

        if (! in_array($privilege, $allowed, true)) {
            throw new InvalidArgumentException("Unknown table privilege [{$privilege}].");
        }

        return strtoupper($privilege);
    }

    /**
     * Quote a string literal (used for the policy command and role names in DO blocks).
     */
    public static function literal(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }
}
