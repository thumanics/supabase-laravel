<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Push;

/**
 * One mutation of a push, as the client sent it and after the controller
 * checked its shape (see PushRequest).
 */
final class Mutation
{
    /**
     * @param  array<string, scalar|null>  $changes  column => the value the client wants
     * @param  array<string, scalar|null>  $base  column => the value the client had when it edited
     */
    public function __construct(
        public readonly string $id,
        public readonly string $table,
        public readonly string $key,
        public readonly array $changes,
        public readonly array $base,
    ) {}
}
