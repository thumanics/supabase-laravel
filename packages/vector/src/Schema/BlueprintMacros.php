<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;
use Illuminate\Support\Fluent;
use InvalidArgumentException;

/**
 * Vector indexes next to the column definition. Laravel already provides
 * `$table->vector('embedding', dimensions: 1536)` and
 * `$table->vectorIndex('embedding')` (HNSW, cosine); these macros add the
 * metric and the index parameters, after Supabase's guide:
 * https://supabase.com/docs/guides/ai/vector-indexes
 *
 *   $table->vector('embedding', 1536);
 *   $table->hnswIndex('embedding', 'cosine', m: 16, efConstruction: 64);
 *   $table->ivfflatIndex('embedding', 'l2', lists: 100);
 *
 * Metrics: `cosine` (<=>), `l2` (<->), `inner_product` (<#>).
 */
final class BlueprintMacros
{
    public const OPERATOR_CLASSES = [
        'cosine' => 'vector_cosine_ops',
        'l2' => 'vector_l2_ops',
        'inner_product' => 'vector_ip_ops',
    ];

    public static function register(): void
    {
        Blueprint::macro('hnswIndex', function (string $column, string $metric = 'cosine', ?string $name = null, ?int $m = null, ?int $efConstruction = null): Fluent {
            /** @var Blueprint $this */
            $with = array_filter(['m' => $m, 'ef_construction' => $efConstruction], fn (?int $value): bool => $value !== null);

            return $this->addCommand('hnswVectorIndex', [
                'column' => $column,
                'index' => $name ?? BlueprintMacros::indexName($this, $column, 'hnsw'),
                'operatorClass' => BlueprintMacros::operatorClass($metric),
                'with' => $with,
            ]);
        });

        Blueprint::macro('ivfflatIndex', function (string $column, string $metric = 'cosine', ?int $lists = null, ?string $name = null): Fluent {
            /** @var Blueprint $this */
            return $this->addCommand('ivfflatVectorIndex', [
                'column' => $column,
                'index' => $name ?? BlueprintMacros::indexName($this, $column, 'ivfflat'),
                'operatorClass' => BlueprintMacros::operatorClass($metric),
                'with' => $lists === null ? [] : ['lists' => $lists],
            ]);
        });

        PostgresGrammar::macro('compileHnswVectorIndex', function (Blueprint $blueprint, Fluent $command): string {
            /** @var PostgresGrammar $this */
            return BlueprintMacros::compile($this, $blueprint, $command, 'hnsw');
        });

        PostgresGrammar::macro('compileIvfflatVectorIndex', function (Blueprint $blueprint, Fluent $command): string {
            /** @var PostgresGrammar $this */
            return BlueprintMacros::compile($this, $blueprint, $command, 'ivfflat');
        });
    }

    public static function operatorClass(string $metric): string
    {
        return self::OPERATOR_CLASSES[$metric]
            ?? throw new InvalidArgumentException("Unknown vector metric [{$metric}]; use cosine, l2 or inner_product.");
    }

    public static function indexName(Blueprint $blueprint, string $column, string $algorithm): string
    {
        return strtolower($blueprint->getPrefix().$blueprint->getTable().'_'.$column.'_'.$algorithm.'_index');
    }

    /**
     * @param  Fluent<string, mixed>  $command
     */
    public static function compile(PostgresGrammar $grammar, Blueprint $blueprint, Fluent $command, string $algorithm): string
    {
        /** @var array<string, int> $with */
        $with = (array) $command->get('with', []);
        $options = $with === [] ? '' : ' with ('.implode(', ', array_map(
            fn (string $key, int $value): string => "{$key} = {$value}",
            array_keys($with),
            $with,
        )).')';

        return sprintf(
            'create index %s on %s using %s (%s %s)%s',
            $grammar->wrap((string) $command->get('index')),
            $grammar->wrapTable($blueprint),
            $algorithm,
            $grammar->wrap((string) $command->get('column')),
            (string) $command->get('operatorClass'),
            $options,
        );
    }
}
