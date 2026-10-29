<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Indexing;

use InvalidArgumentException;

/**
 * One entry of `config('vector.tables')`: which text columns feed which
 * vector column of a table.
 */
final class EmbeddedTable
{
    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /**
     * @param  list<string>  $sources
     */
    public function __construct(
        public readonly string $table,
        public readonly array $sources,
        public readonly string $column = 'embedding',
        public readonly string $hashColumn = 'embedding_hash',
        public readonly ?int $dimensions = null,
        public readonly ?string $provider = null,
        public readonly string $key = 'id',
        public readonly string $separator = "\n\n",
    ) {
        foreach ([$table, $column, $hashColumn, $key, ...$sources] as $identifier) {
            if (preg_match(self::IDENTIFIER, $identifier) !== 1) {
                throw new InvalidArgumentException("vector.tables.{$table}: [{$identifier}] is not a valid column name.");
            }
        }

        if ($sources === []) {
            throw new InvalidArgumentException("vector.tables.{$table}: `sources` needs at least one column.");
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public static function fromConfig(string $table, array $entry, string $separator): self
    {
        $sources = $entry['sources'] ?? [];
        $column = (string) ($entry['column'] ?? 'embedding');

        return new self(
            table: $table,
            sources: array_values(array_map('strval', is_array($sources) ? $sources : [$sources])),
            column: $column,
            hashColumn: (string) ($entry['hash_column'] ?? $column.'_hash'),
            dimensions: isset($entry['dimensions']) ? (int) $entry['dimensions'] : null,
            provider: isset($entry['provider']) && $entry['provider'] !== '' ? (string) $entry['provider'] : null,
            key: (string) ($entry['key'] ?? 'id'),
            separator: (string) ($entry['separator'] ?? $separator),
        );
    }

    /**
     * The text to embed for a row: the non-empty sources, in order, joined
     * by the separator.
     *
     * @param  array<string, mixed>  $row
     */
    public function text(array $row): string
    {
        $parts = [];
        foreach ($this->sources as $source) {
            $value = $row[$source] ?? null;
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($value !== '') {
                $parts[] = $value;
            }
        }

        return implode($this->separator, $parts);
    }

    public function hash(string $text): string
    {
        return hash('sha256', $text);
    }

    /**
     * @return list<string>
     */
    public function readColumns(): array
    {
        return array_values(array_unique([$this->key, ...$this->sources, $this->hashColumn]));
    }
}
