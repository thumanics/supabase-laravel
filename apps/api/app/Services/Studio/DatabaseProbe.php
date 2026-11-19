<?php

declare(strict_types=1);

namespace App\Services\Studio;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One defensive probe of the database for the Studio screens: the query runs
 * in its own transaction with a statement timeout, so a slow catalog or a
 * missing privilege never takes the page down. Callers turn a Throwable into
 * a short `reason()` code, never the message of the driver.
 */
class DatabaseProbe
{
    public const DEFAULT_TIMEOUT_MS = 3000;

    /**
     * @param  list<mixed>  $bindings
     * @return list<object>
     */
    public function rows(string $sql, array $bindings = [], int $timeoutMs = self::DEFAULT_TIMEOUT_MS, ?string $connection = null): array
    {
        $database = DB::connection($connection);

        return $database->transaction(static function () use ($database, $sql, $bindings, $timeoutMs): array {
            $database->statement('set local statement_timeout = '.max(1, $timeoutMs));

            return array_values($database->select($sql, $bindings));
        });
    }

    /**
     * A short reason, never the message of the driver (it names servers).
     */
    public function reason(Throwable $e): string
    {
        $previous = $e->getPrevious() ?? $e;
        $state = (string) $previous->getCode();
        $message = $previous->getMessage();

        return match (true) {
            $state === '42501' => 'insufficient_privilege',
            $state === '57014' => 'timeout',
            $state === '55000' => 'not_loaded',
            $state === '42P01', $state === '42883', $state === '42704', $state === '42703' => 'unsupported',
            $state === '7', str_starts_with($state, '08'), str_contains($message, 'SQLSTATE[08') => 'unreachable',
            default => 'error',
        };
    }

    /**
     * Text from a catalog or a session: invalid bytes (a SQL_ASCII database
     * can hold anything) are replaced so that the JSON answer never fails.
     */
    public static function clean(?string $text): ?string
    {
        return $text === null ? null : mb_scrub($text, 'UTF-8');
    }

    /**
     * A query text with its passwords masked: `password 'x'`, `password = 'x'`
     * (alter role, user mappings) and `password=x` (connection strings of
     * dblink / postgres_fdw), before it is shown or logged.
     */
    public static function redact(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $quoted = preg_replace('/\b(password(?:\s*=\s*|\s+))(\'(?:[^\']|\'\')*\'?|"[^"]*"?)/i', '$1***', $text);

        return preg_replace('/\b(password\s*=\s*)([^\s,;)\'"*]+)/i', '$1***', $quoted ?? '') ?? '';
    }
}
