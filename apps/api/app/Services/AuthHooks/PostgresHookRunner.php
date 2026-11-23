<?php

declare(strict_types=1);

namespace App\Services\AuthHooks;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Calls `schema.function(event jsonb) returns jsonb` under the dedicated
 * role (config auth-hooks.postgres.role) with a statement timeout.
 *
 * The call runs in its own (nested) transaction: when the function raises
 * or times out, only that savepoint is rolled back, so the transaction of
 * the request (a token refresh holding a row lock, the `rls` middleware)
 * goes on. On success the role and the timeout the caller had are put back
 * by name: never RESET ROLE, which under the `rls` middleware would hand the
 * rest of the request to the connection role.
 */
class PostgresHookRunner
{
    public const TARGET = '/^([a-z_][a-z0-9_]{0,62})\.([a-z_][a-z0-9_]{0,62})$/';

    private const SYSTEM_SCHEMAS = ['pg_catalog', 'information_schema', 'pg_toast'];

    public function __construct(private readonly DatabaseManager $db) {}

    /**
     * `schema.function` split, or null when it is not a plain qualified name.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parse(string $target): ?array
    {
        if (preg_match(self::TARGET, $target, $matches) !== 1 || in_array($matches[1], self::SYSTEM_SCHEMAS, true) || str_starts_with($matches[1], 'pg_')) {
            return null;
        }

        return [$matches[1], $matches[2]];
    }

    /**
     * Whether `schema.function(jsonb) returns jsonb` exists.
     */
    public function exists(string $target): bool
    {
        $parts = self::parse($target);

        if ($parts === null) {
            return false;
        }

        $row = $this->connection()->selectOne(
            <<<'SQL'
                select count(*) as n
                from pg_catalog.pg_proc p
                join pg_catalog.pg_namespace n on n.oid = p.pronamespace
                where n.nspname = ? and p.proname = ? and p.prokind = 'f'
                  and p.pronargs = 1 and p.proargtypes[0] = 'jsonb'::regtype and p.prorettype = 'jsonb'::regtype
                SQL,
            $parts,
        );

        return (int) ($row->n ?? 0) > 0;
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     *
     * @throws HookError
     */
    public function call(string $target, array $event, int $timeoutMs): array
    {
        $parts = self::parse($target);
        $role = (string) config('auth-hooks.postgres.role', 'supabase_auth_admin');

        if ($parts === null || preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new HookError('misconfigured', 'The function name or the hook role is not a plain identifier.');
        }

        $connection = $this->connection();

        if ($connection->getDriverName() !== 'pgsql') {
            throw new HookError('misconfigured', 'PostgreSQL hooks need a PostgreSQL connection.');
        }

        $payload = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($payload === false) {
            throw new HookError('invalid_event', 'The event could not be encoded.');
        }

        try {
            $raw = $connection->transaction(function () use ($connection, $parts, $role, $payload, $timeoutMs): mixed {
                $before = $connection->selectOne("select current_user as role, current_setting('statement_timeout') as statement_timeout");

                $connection->unprepared('SET LOCAL ROLE '.$this->quote($role));
                $connection->select("select set_config('statement_timeout', ?, true)", [(string) max(1, $timeoutMs)]);

                $row = $connection->selectOne('select '.$this->quote($parts[0]).'.'.$this->quote($parts[1]).'(?::jsonb) as result', [$payload]);

                // Reached on success only: a failure rolls the savepoint
                // back, and both settings with it.
                $connection->unprepared('SET LOCAL ROLE '.$this->quote((string) $before->role));
                $connection->select("select set_config('statement_timeout', ?, true)", [(string) $before->statement_timeout]);

                return $row->result ?? null;
            });
        } catch (QueryException $exception) {
            throw $this->translate($exception);
        } catch (Throwable $exception) {
            throw new HookError('database', class_basename($exception), $exception);
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($decoded)) {
            throw new HookError('invalid_response', 'The function did not return a JSON object.');
        }

        return $decoded;
    }

    private function translate(QueryException $exception): HookError
    {
        $state = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        // The driver message without the statement and its bindings (the event).
        $detail = mb_substr((string) ($exception->errorInfo[2] ?? ''), 0, 300);

        return match ($state) {
            '57014' => new HookError('timeout', 'The function did not answer in time.', $exception),
            '42883' => new HookError('misconfigured', 'The function does not exist with the signature (jsonb).', $exception),
            '42501' => new HookError('misconfigured', 'The hook role may not run the function: '.$detail, $exception),
            '42704' => new HookError('misconfigured', 'The hook role does not exist.', $exception),
            default => new HookError('database', "SQLSTATE {$state}: {$detail}", $exception),
        };
    }

    private function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private function connection(): Connection
    {
        return $this->db->connection();
    }
}
