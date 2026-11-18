<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Push;

use SupabaseLaravel\Rest\Exceptions\RestException;

/**
 * One mutation of a push, as the client sent it and after the controller
 * checked its shape (see PushPayload).
 *
 *  - `update`: `changes` (column => wanted value) and `base` (column => the
 *    value the device had when it edited);
 *  - `insert`: `values` of the new row; `key` is the identifier the device
 *    chose (a reserved integer, or a UUID it generated);
 *  - `delete`: `base`, optional, the values the device had of the row; when
 *    given and the server's row differs, nothing is deleted.
 */
final class Mutation
{
    public const UPDATE = 'update';

    public const INSERT = 'insert';

    public const DELETE = 'delete';

    public const KINDS = [self::UPDATE, self::INSERT, self::DELETE];

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $values
     */
    public function __construct(
        public readonly string $id,
        public readonly string $table,
        public readonly string $key,
        public readonly array $changes,
        public readonly array $base,
        public readonly string $kind = self::UPDATE,
        public readonly array $values = [],
        public readonly ?string $scope = null,
        public readonly ?RestException $refusal = null,
    ) {}
}
