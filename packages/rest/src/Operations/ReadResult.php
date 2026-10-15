<?php

namespace SupabaseLaravel\Rest\Operations;

use Illuminate\Database\Eloquent\Collection;

final class ReadResult
{
    public function __construct(
        public readonly Collection $entities,
        public readonly int $offset,
        public readonly ?int $total,
    ) {}

    /**
     * `Content-Range` value: `0-9/42`, `*\/42` when empty, `0-9/*` without count.
     */
    public function contentRange(): string
    {
        $total = $this->total ?? '*';
        $count = $this->entities->count();

        if ($count === 0) {
            return "*/{$total}";
        }

        return $this->offset.'-'.($this->offset + $count - 1).'/'.$total;
    }

    public function isPartial(): bool
    {
        return $this->total !== null
            && ($this->offset > 0 || $this->offset + $this->entities->count() < $this->total);
    }
}
