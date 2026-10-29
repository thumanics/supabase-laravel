<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Indexing;

/**
 * What RefreshRowEmbedding did with a row.
 */
enum RefreshOutcome: string
{
    /** The source text is the one already embedded (same hash): nothing done. */
    case Unchanged = 'unchanged';

    /** A new embedding was written. */
    case Updated = 'updated';

    /** Every source is empty: the embedding was set to NULL. */
    case Cleared = 'cleared';

    /** No row with that key (deleted meanwhile). */
    case Missing = 'missing';
}
