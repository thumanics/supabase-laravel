<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Share of the blocks read from the buffer cache of this database: under
 * config studio.advisor.cache_hit_min_ratio (99 %), the working set does not
 * fit in memory.
 */
final class CacheHitRatioRule extends BaseRule
{
    public function id(): string
    {
        return 'cache_hit_ratio';
    }

    public function category(): string
    {
        return self::PERFORMANCE;
    }

    public function run(): array
    {
        $row = $this->rows(<<<'SQL'
            select blks_hit, blks_read, current_setting('shared_buffers') as shared_buffers
            from pg_stat_database
            where datname = current_database()
            SQL)[0] ?? null;

        if ($row === null) {
            return [];
        }

        $total = (int) $row->blks_hit + (int) $row->blks_read;
        $ratio = $total > 0 ? (int) $row->blks_hit / $total : 1.0;

        if ($total < (int) $this->setting('cache_hit_min_blocks', 10000) || $ratio >= (float) $this->setting('cache_hit_min_ratio', 0.99)) {
            return [];
        }

        return [new Finding(
            Finding::WARNING,
            'database',
            ['percent' => round($ratio * 100, 2), 'shared_buffers' => $row->shared_buffers],
            "-- shared_buffers is {$row->shared_buffers}. Raise it (about a quarter of the RAM), then restart PostgreSQL:\nalter system set shared_buffers = '<size>';",
        )];
    }
}
