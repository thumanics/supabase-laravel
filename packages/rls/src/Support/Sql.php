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
     * Validate a list of table privileges.
     *
     * @param  list<string>  $privileges
     */
    public static function privileges(array $privileges): string
    {
        $allowed = ['select', 'insert', 'update', 'delete', 'truncate', 'references', 'trigger', 'all'];

        $normalized = array_map(static function (string $privilege) use ($allowed): string {
            $privilege = strtolower(trim($privilege));

            if (! in_array($privilege, $allowed, true)) {
                throw new InvalidArgumentException("Unknown table privilege [{$privilege}].");
            }

            return $privilege;
        }, $privileges);

        return strtoupper(implode(', ', $normalized));
    }

    /**
     * Quote a string literal (used for the policy command and role names in DO blocks).
     */
    public static function literal(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }
}
