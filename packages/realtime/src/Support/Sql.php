<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Support;

use InvalidArgumentException;

/**
 * Identifier and literal quoting for the DDL the package generates. Nothing
 * here ever comes from user input: table names come from config, migrations
 * and the catalog.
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
     * A bare identifier (no schema, no quotes): table names, NOTIFY channels.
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
