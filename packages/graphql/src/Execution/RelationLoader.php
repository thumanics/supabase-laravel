<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Execution;

use GraphQL\Deferred;
use Illuminate\Http\Request;
use SupabaseLaravel\GraphQL\Exceptions\GraphQLError;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Query\Condition;
use Throwable;

/**
 * Resolves one relation field for every parent row of a result at once:
 * the join values are collected while the parents are resolved, then ONE
 * read of the related table (`column=in.(...)`, through the Data API like
 * any other read) serves them all. The read is bounded: beyond the cap the
 * field fails rather than hand out truncated lists.
 */
final class RelationLoader
{
    /** @var array<string, true> join values waiting for the next read */
    private array $pending = [];

    /** @var array<string, list<Row>> related rows by join value, for the values already read */
    private array $loaded = [];

    private ?Throwable $failure = null;

    /**
     * @param  string  $column  column of `$table` holding the join value
     * @param  array<string, mixed>|null  $filter
     * @param  list<array<string, string|null>>  $orderBy
     */
    public function __construct(
        private readonly TableExecutor $executor,
        private readonly QueryFactory $queries,
        private readonly Request $request,
        private readonly string $table,
        private readonly string $column,
        private readonly ?array $filter,
        private readonly array $orderBy,
        private readonly int $cap,
    ) {}

    /**
     * The single related row (the referenced side of a foreign key).
     */
    public function one(int|string $key): Deferred
    {
        $this->pending[(string) $key] = true;

        return new Deferred(fn (): ?Row => $this->rowsOf((string) $key)[0] ?? null);
    }

    /**
     * The related rows (the referencing side), as a connection sliced per parent.
     */
    public function many(int|string $key, int $limit, int $offset): Deferred
    {
        $this->pending[(string) $key] = true;

        return new Deferred(function () use ($key, $limit, $offset): array {
            $rows = $this->rowsOf((string) $key);

            return (new Page(array_slice($rows, $offset, $limit), $offset, count($rows), count($rows) > $offset + $limit))->toConnection();
        });
    }

    /**
     * @return list<Row>
     */
    private function rowsOf(string $key): array
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        if (! isset($this->loaded[$key])) {
            try {
                $this->load();
            } catch (Throwable $exception) {
                throw $this->failure = $exception;
            }
        }

        return $this->loaded[$key] ?? [];
    }

    private function load(): void
    {
        $keys = array_map(fn (int|string $key): string => (string) $key, array_keys($this->pending));
        $this->pending = [];

        $query = $this->queries->make($this->filter, $this->orderBy, conditions: [new Condition($this->column, 'in', $keys)]);
        $page = $this->executor->read($this->request, $this->table, $query, probe: true, cap: $this->cap);
        if ($page->hasMore) {
            throw new GraphQLError(new RestException(
                400,
                'PGRST103',
                "Too many related rows in '{$this->table}'",
                'One relation query may read at most '.count($page->rows).' rows for all the parent rows together.',
                'Request fewer parent rows or narrow the relation with `filter`.',
            ));
        }

        foreach ($keys as $key) {
            $this->loaded[$key] = [];
        }
        foreach ($page->rows as $row) {
            $value = $row->model->getAttribute($this->column);
            if (is_int($value) || is_string($value)) {
                $this->loaded[(string) $value][] = $row;
            }
        }
    }
}
