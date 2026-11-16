<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Execution;

/**
 * A slice of rows read from one table.
 */
final class Page
{
    /**
     * @param  list<Row>  $rows
     * @param  int|null  $total  rows matching the filter, when it was counted
     * @param  bool  $hasMore  rows exist after this slice (only known when the read probed for it)
     */
    public function __construct(
        public readonly array $rows,
        public readonly int $offset,
        public readonly ?int $total,
        public readonly bool $hasMore,
    ) {}

    /**
     * The value of a `{Table}Connection`.
     *
     * @return array{nodes: list<Row>, totalCount: int|null, pageInfo: array{hasNextPage: bool, hasPreviousPage: bool}}
     */
    public function toConnection(): array
    {
        return [
            'nodes' => $this->rows,
            'totalCount' => $this->total,
            'pageInfo' => ['hasNextPage' => $this->hasMore, 'hasPreviousPage' => $this->offset > 0],
        ];
    }
}
