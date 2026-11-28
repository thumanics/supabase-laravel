<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Support;

use Illuminate\Database\ConnectionInterface;

/**
 * `statement_timeout` of the transaction a Data API request runs in
 * (`rest.statement_timeout_ms`, PostgreSQL only): a filter chosen by the
 * client (a regular expression, a full-text search, a deep embed) cannot
 * keep a connection busy longer than that. PostgreSQL cancels the
 * statement (57014) and the request answers with that error.
 *
 * Set with `set_config(..., true)`: local to the transaction, so nothing
 * leaks to the next request of a reused connection.
 */
final class StatementTimeout
{
    /**
     * Call inside the transaction of the request.
     */
    public static function apply(ConnectionInterface $connection): void
    {
        $milliseconds = (int) config('rest.statement_timeout_ms', 8000);

        if ($milliseconds <= 0 || ! method_exists($connection, 'getDriverName') || $connection->getDriverName() !== 'pgsql') {
            return;
        }

        $connection->select("select set_config('statement_timeout', ?, true)", [$milliseconds.'ms']);
    }
}
