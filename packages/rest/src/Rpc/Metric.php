<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Rpc;

/**
 * pgvector distance operators and the `similarity` each one is reported
 * as (higher is closer, so `match_threshold` always means "at least").
 * https://github.com/pgvector/pgvector#querying
 */
enum Metric: string
{
    case Cosine = 'cosine';
    case L2 = 'l2';
    case InnerProduct = 'inner_product';

    public function operator(): string
    {
        return match ($this) {
            self::Cosine => '<=>',
            self::L2 => '<->',
            self::InnerProduct => '<#>',
        };
    }

    /**
     * SQL of the similarity, `$distance` being the distance expression:
     * cosine 1 - d (Supabase's match_documents), l2 1 / (1 + d),
     * inner product -d (pgvector's <#> is the negative inner product).
     */
    public function similarity(string $distance): string
    {
        return match ($this) {
            self::Cosine => "1 - ({$distance})",
            self::L2 => "1 / (1 + ({$distance}))",
            self::InnerProduct => "-({$distance})",
        };
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_map(fn (self $metric): string => $metric->value, self::cases());
    }
}
