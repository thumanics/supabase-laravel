<?php

namespace SupabaseLaravel\Rest\Exceptions;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An error rendered in the PostgREST shape: `{code, details, hint, message}`.
 *
 * Codes follow PostgREST: `PGRSTxxx` for API errors, SQLSTATE codes for
 * database-like errors (42501 permission denied, 42703 unknown column...),
 * and `PTxxx` when only an HTTP status is meaningful (PostgREST's own
 * convention for custom statuses).
 */
class RestException extends RuntimeException implements Responsable
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?string $details = null,
        public readonly ?string $hint = null,
    ) {
        parent::__construct($message);
    }

    public static function tableNotFound(string $table, string $schema = 'public'): self
    {
        return new self(404, 'PGRST205', "Could not find the table '{$schema}.{$table}' in the schema cache", null, 'Only the tables registered in config/rest.php are exposed.');
    }

    /**
     * `Accept-Profile` / `Content-Profile` naming a schema that is not in
     * `rest.schemas`.
     *
     * @param  list<string>  $exposed
     */
    public static function schemaNotExposed(string $schema, array $exposed): self
    {
        return new self(406, 'PGRST106', "Invalid schema: {$schema}", null, 'Only the following schemas are exposed: '.implode(', ', $exposed));
    }

    /**
     * `posts.title=eq.x` without `posts(...)` in `select=`.
     */
    public static function embedNotSelected(string $embed): self
    {
        return new self(400, 'PGRST108', "'{$embed}' is not an embedded resource in this request", null, "Verify that '{$embed}' is included in the 'select' query parameter.");
    }

    /**
     * PUT whose filters are not exactly `key=eq.value`.
     */
    public static function putFilters(string $key): self
    {
        return new self(405, 'PGRST105', "Filters must include all and only primary key columns with 'eq' operators", null, "Address the row by its key: ?{$key}=eq.<value>");
    }

    public static function putRange(): self
    {
        return new self(400, 'PGRST114', 'limit/offset querystring parameters are not allowed for PUT');
    }

    public static function putKeyMismatch(): self
    {
        return new self(400, 'PGRST115', 'Payload values do not match URL in primary key column(s)');
    }

    /**
     * A function called with a verb its volatility does not allow.
     */
    public static function functionVerb(string $function, string $details): self
    {
        return new self(405, 'PGRST101', 'Only GET and POST verbs are allowed for rpc', $details, "Call {$function} with POST.");
    }

    public static function parse(string $message, ?string $details = null): self
    {
        return new self(400, 'PGRST100', $message, $details);
    }

    public static function unsupported(string $feature, ?string $hint = null): self
    {
        return new self(400, 'PGRST100', "{$feature} is not supported by this Data API", null, $hint);
    }

    public static function invalidBody(string $details): self
    {
        return new self(400, 'PGRST102', 'Empty or invalid json', $details);
    }

    public static function columnNotFound(string $table, string $column): self
    {
        return new self(400, '42703', "column {$table}.{$column} does not exist");
    }

    public static function columnNotAllowed(string $table, string $column, string $usage, string $hint): self
    {
        return new self(403, '42501', "permission denied to {$usage} column {$table}.{$column}", null, $hint);
    }

    public static function relationshipNotFound(string $table, string $embed, ?string $hint = null): self
    {
        return new self(400, 'PGRST200', "Could not find a relationship between '{$table}' and '{$embed}' in the schema cache", null, $hint);
    }

    public static function permissionDenied(string $table, bool $authenticated, ?string $details = null): self
    {
        return new self($authenticated ? 403 : 401, '42501', "permission denied for table {$table}", $details);
    }

    public static function notSingular(int $rows): self
    {
        return new self(406, 'PGRST116', 'JSON object requested, multiple (or no) rows returned', "The result contains {$rows} rows");
    }

    public static function whereClauseRequired(string $statement): self
    {
        return new self(400, '21000', "{$statement} requires a WHERE clause", null, 'Add a filter (e.g. ?id=eq.1) to the request.');
    }

    public static function rangeNotSatisfiable(int $offset, int $total): self
    {
        return new self(416, 'PGRST103', 'Requested range not satisfiable', "An offset of {$offset} was requested, but there are only {$total} rows.");
    }

    public static function maxAffectedExceeded(int $affected, int $max): self
    {
        return new self(400, 'PGRST124', 'Query result exceeds max-affected preference constraint', "The query affects {$affected} rows");
    }

    public static function functionNotFound(string $function, ?string $hint = null, string $schema = 'public'): self
    {
        return new self(404, 'PGRST202', "Could not find the function {$schema}.{$function} in the schema cache", null, $hint);
    }

    /**
     * Arguments of an RPC call that do not fit: SQLSTATE 22023
     * (invalid_parameter_value), one message per argument in `details`.
     *
     * @param  array<string, list<string>>  $errors
     */
    public static function invalidArguments(string $function, array $errors): self
    {
        return new self(400, '22023', "invalid arguments for function public.{$function}", (string) json_encode($errors, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array{code: string, details: ?string, hint: ?string, message: string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->errorCode,
            'details' => $this->details,
            'hint' => $this->hint,
            'message' => $this->getMessage(),
        ];
    }

    public function toResponse($request): JsonResponse
    {
        return new JsonResponse($this->toArray(), $this->status);
    }

    /**
     * An API error is an expected outcome, never an incident to log.
     */
    public function report(): void {}
}
