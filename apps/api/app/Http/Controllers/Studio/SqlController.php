<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Branches\BranchConnection;
use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\SqlQueryRequest;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use Throwable;

/**
 * Studio > SQL: runs one statement an administrator wrote.
 *
 * - read mode (default): READ ONLY transaction, always rolled back, run as
 *   the role `supabase_read_only_user` when it is usable (a write fails on
 *   privileges even if the transaction were turned back to read write);
 * - write mode (`write: true`, only when config studio.sql.allow_writes):
 *   committed;
 * - one statement per run (the extended protocol refuses several), a
 *   statement timeout, a cap on the rows returned, secret-looking columns
 *   masked, and a line in the activity log for every run;
 * - with a branch selected (`X-Branch`, App\Http\Middleware\UseStudioBranch)
 *   the statement runs on the branch, never on the main database or its
 *   read replica.
 */
class SqlController extends Controller
{
    private const MASK = '••••••';

    /** The NOLOGIN role of read mode (pg_read_all_data, BYPASSRLS). */
    public const READ_ONLY_ROLE = 'supabase_read_only_user';

    public function __construct(private readonly BranchConnection $branch) {}

    public function __invoke(SqlQueryRequest $request): JsonResponse
    {
        $sql = $request->sql();
        $write = $request->boolean('write');

        if ($write && ! (bool) config('studio.sql.allow_writes')) {
            return new JsonResponse(['message' => __('studio.sql_writes_disabled')], 403);
        }

        $maxRows = max(1, (int) config('studio.sql.max_rows', 500));
        $started = microtime(true);

        $connection = DB::connection($this->branch->name() ?? ($write ? null : config('studio.sql.read_connection')));
        $connection->beginTransaction();

        try {
            $connection->statement('set local statement_timeout = '.max(100, (int) config('studio.sql.timeout_ms', 10000)));

            if (! $write) {
                $connection->statement('set local transaction_read_only = on');
                $this->useReadOnlyRole($connection);
            }

            $statement = $connection->getPdo()->prepare($sql);
            $statement->execute();

            $columns = [];
            $rows = [];
            $truncated = false;

            for ($index = 0; $index < $statement->columnCount(); $index++) {
                $columns[] = (string) ($statement->getColumnMeta($index)['name'] ?? "column_{$index}");
            }

            if ($columns !== []) {
                while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                    if (count($rows) === $maxRows) {
                        $truncated = true;
                        break;
                    }
                    $rows[] = $this->present($columns, $row);
                }
            }

            $affected = $columns === [] ? $statement->rowCount() : null;
            $statement->closeCursor();

            $write ? $connection->commit() : $connection->rollBack();
        } catch (Throwable $exception) {
            $connection->rollBack();
            $this->audit($request, $sql, $write, null, $exception->getMessage());

            return new JsonResponse(['message' => $this->cleanMessage($exception)], 422);
        }

        $this->audit($request, $sql, $write, $affected ?? count($rows), null);

        return new JsonResponse(['data' => [
            'columns' => $columns,
            'rows' => $rows,
            'row_count' => count($rows),
            'truncated' => $truncated,
            'affected' => $affected,
            'read_only' => ! $write,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]]);
    }

    /**
     * Read mode runs as `supabase_read_only_user` (migration
     * create_supabase_read_only_user_role) when it is usable here: it exists,
     * bypasses RLS (an administrator reads every row, as before), reads
     * through pg_read_all_data and the connection role may switch to it.
     * Writes then fail on privileges even if the statement could turn the
     * transaction back to read write. Checked first, because a failed SET
     * ROLE would abort the transaction: otherwise the read-only transaction
     * stays the only guard, as before.
     */
    private function useReadOnlyRole(ConnectionInterface $connection): void
    {
        $usable = $connection->selectOne(<<<'SQL'
            select exists (
                select 1 from pg_catalog.pg_roles r
                where r.rolname = ?
                  and r.rolbypassrls
                  and pg_catalog.pg_has_role(r.oid, 'pg_read_all_data', 'USAGE')
                  and pg_catalog.pg_has_role(current_user, r.oid, 'MEMBER')
            ) as usable
            SQL, [self::READ_ONLY_ROLE]);

        if ($usable !== null && (bool) $usable->usable) {
            $connection->statement('set local role '.self::READ_ONLY_ROLE);
        }
    }

    /**
     * @param  list<string>  $columns
     * @param  array<int, mixed>  $row
     * @return list<mixed>
     */
    private function present(array $columns, array $row): array
    {
        $pattern = (string) config('studio.sql.masked_columns', '');
        $values = [];

        foreach ($row as $index => $value) {
            if (is_resource($value)) {
                $value = '[binary]';
            } elseif (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $value = '[binary]';
            }

            if ($value !== null && $pattern !== '' && preg_match($pattern, $columns[$index] ?? '') === 1) {
                $value = self::MASK;
            }

            $values[] = $value;
        }

        return $values;
    }

    /** The message of PostgreSQL, without the SQL and bindings Laravel appends. */
    private function cleanMessage(Throwable $exception): string
    {
        $message = $exception->getPrevious()?->getMessage() ?? $exception->getMessage();

        return Str::limit(trim((string) preg_replace('/\s+/', ' ', $message)), 600);
    }

    private function audit(SqlQueryRequest $request, string $sql, bool $write, ?int $rows, ?string $error): void
    {
        activity('studio')
            ->causedBy($request->user())
            ->event($write ? 'sql.write' : 'sql.read')
            ->withProperties([
                'query' => Str::limit($sql, 2000),
                'rows' => $rows,
                'error' => $error === null ? null : Str::limit($error, 300),
                'branch' => $this->branch->branch()?->name,
                'ip' => $request->ip(),
            ])
            ->log('studio sql');
    }
}
