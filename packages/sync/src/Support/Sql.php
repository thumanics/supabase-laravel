<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Support;

use InvalidArgumentException;

/**
 * Identifier and literal quoting for the DDL the package generates. Nothing
 * here comes from user input: table names come from config and the catalog.
 */
final class Sql
{
    public static function identifier(string $name): string
    {
        return '"'.self::name($name).'"';
    }

    /**
     * A bare identifier (no schema, no quotes).
     */
    public static function name(string $name): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid SQL name [{$name}].");
        }

        return $name;
    }

    public static function literal(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }
}
