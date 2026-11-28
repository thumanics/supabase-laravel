<?php

declare(strict_types=1);

namespace App\Services\Studio\Database;

use App\Branches\BranchConnection;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * The one path of the Studio > Database screens (roles, extensions,
 * functions, triggers) that changes the database: ONE statement (the
 * extended protocol refuses several), in a transaction with a statement
 * timeout, then a line in the activity log. A refusal of PostgreSQL comes
 * back as a 422 with its message and leaves nothing behind.
 */
class StatementRunner
{
    public function __construct(private readonly BranchConnection $branch) {}

    /** The connection the screens work on: the branch of the request, or the main database. */
    public function connection(): Connection
    {
        return $this->branch->connection();
    }

    /** A name as one quoted identifier: whatever it holds stays a name. */
    public static function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    /**
     * @return list<string>
     */
    public function systemSchemas(): array
    {
        return array_values((array) config('studio.database_objects.system_schemas', []));
    }

    public function run(Request $request, string $sql, string $event, string $log, int $status = 200, ?string $audited = null, ?Closure $guard = null): JsonResponse
    {
        $connection = $this->connection();
        $connection->beginTransaction();

        try {
            $connection->statement('set local statement_timeout = '.max(100, (int) config('studio.database_objects.statement_timeout_ms', 15000)));
            $verify = $guard?->__invoke($connection);
            $connection->getPdo()->prepare($sql)->execute();

            if ($verify !== null && ($refusal = $verify()) !== null) {
                $connection->rollBack();

                return new JsonResponse(['message' => $refusal], 422);
            }

            $connection->commit();
        } catch (Throwable $exception) {
            $connection->rollBack();

            return new JsonResponse(['message' => self::message($exception)], 422);
        }

        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties(['statement' => Str::limit($audited ?? $sql, 2000), 'ip' => $request->ip(), 'branch' => $this->branch->branch()?->name])
            ->log($log);

        return new JsonResponse(['data' => ['statement' => $audited ?? $sql]], $status);
    }

    /** The message of PostgreSQL, without the SQL and bindings Laravel appends. */
    public static function message(Throwable $exception): string
    {
        $message = $exception->getPrevious()?->getMessage() ?? $exception->getMessage();

        return Str::limit(trim((string) preg_replace('/\s+/', ' ', $message)), 600);
    }
}
