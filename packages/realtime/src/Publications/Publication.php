<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Publications;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * A published table, as declared in config('realtime.publications'):
 * which events its trigger captures and how its changes are delivered.
 */
final class Publication
{
    public const EVENTS = ['insert', 'update', 'delete'];

    public const VISIBILITY_ROW = 'row';

    public const VISIBILITY_TABLE = 'table';

    /**
     * @param  list<string>  $events  subset of self::EVENTS
     * @param  string  $visibility  'row' or 'table'
     * @param  list<string>  $hidden  columns never stored in the outbox nor sent
     * @param  array{0: string, 1?: string}|null  $can  Gate ability (and optional class/model) required to join the table channel
     */
    public function __construct(
        public readonly string $table,
        public readonly array $events = self::EVENTS,
        public readonly string $visibility = self::VISIBILITY_ROW,
        public readonly array $hidden = [],
        public readonly ?array $can = null,
    ) {
        if (! in_array($visibility, [self::VISIBILITY_ROW, self::VISIBILITY_TABLE], true)) {
            throw new InvalidArgumentException("Publication [{$table}]: visibility must be 'row' or 'table', [{$visibility}] given.");
        }

        if ($events === [] || array_diff($events, self::EVENTS) !== []) {
            throw new InvalidArgumentException("Publication [{$table}]: events must be a non-empty subset of insert, update, delete.");
        }
    }

    /**
     * Options: `events`, `visibility`, `hidden`, `can` and `model`, an
     * Eloquent class whose $hidden attributes join the `hidden` list, so a
     * table published with its model never leaks what the model itself
     * keeps out of its JSON.
     *
     * @param  string|array<string, mixed>  $options
     */
    public static function fromConfig(string $table, string|array $options): self
    {
        if (is_string($options)) {
            return new self($options);
        }

        $events = array_values(array_map(
            static fn (mixed $event): string => strtolower((string) $event),
            (array) ($options['events'] ?? self::EVENTS),
        ));
        $hidden = array_values(array_unique([
            ...self::modelHidden($table, $options['model'] ?? null),
            ...array_map(static fn (mixed $column): string => (string) $column, (array) ($options['hidden'] ?? [])),
        ]));
        $can = $options['can'] ?? null;

        if ($can !== null) {
            $can = is_array($can) ? array_values(array_map(static fn (mixed $part): string => (string) $part, $can)) : [(string) $can];

            if ($can === [] || count($can) > 2) {
                throw new InvalidArgumentException("Publication [{$table}]: 'can' must be [ability] or [ability, class].");
            }
        }

        /** @var array{0: string, 1?: string}|null $can */
        return new self(
            $table,
            $events,
            (string) ($options['visibility'] ?? self::VISIBILITY_ROW),
            $hidden,
            $can,
        );
    }

    public function isRowLevel(): bool
    {
        return $this->visibility === self::VISIBILITY_ROW;
    }

    /**
     * The $hidden attributes of the model given as `model` option.
     *
     * @return list<string>
     */
    private static function modelHidden(string $table, mixed $model): array
    {
        if ($model === null) {
            return [];
        }

        if (! is_string($model) || ! is_subclass_of($model, Model::class)) {
            throw new InvalidArgumentException("Publication [{$table}]: 'model' must be an Eloquent model class.");
        }

        return array_values(array_map(static fn (mixed $column): string => (string) $column, (new $model)->getHidden()));
    }

    /**
     * @param  'INSERT'|'UPDATE'|'DELETE'  $operation
     */
    public function captures(string $operation): bool
    {
        return in_array(strtolower($operation), $this->events, true);
    }
}
