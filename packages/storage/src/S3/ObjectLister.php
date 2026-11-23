<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\S3;

use Illuminate\Database\Eloquent\Builder;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * ListObjects of S3: the names of a bucket in byte order (collation "C",
 * what S3 clients expect), filtered by prefix, grouped by delimiter into
 * common prefixes, paged by "everything after this name".
 *
 * Each query is bounded; a common prefix is jumped over in one step (the
 * next query starts after everything that begins with it), so a folder of
 * a million objects costs one row.
 *
 * Each jump is one query: a call makes at most `$maxPrefixJumps` of them,
 * then answers a truncated page whose continuation resumes after the last
 * prefix (S3 allows a page shorter than max-keys). A bucket of a thousand
 * folders costs ten bounded calls, never a thousand queries in one.
 */
final class ObjectLister
{
    /** Greater than any name that starts with the prefix it is appended to. */
    private const LAST = "\u{10FFFF}";

    public function __construct(private readonly int $maxPrefixJumps = 100) {}

    /**
     * @return array{objects: list<StorageObject>, prefixes: list<string>, truncated: bool, next: string}
     */
    public function list(Bucket $bucket, string $prefix, string $delimiter, string $after, int $maxKeys): array
    {
        $objects = [];
        $prefixes = [];
        $count = 0;
        $jumps = 0;
        $cursor = $after;
        $truncated = false;
        $next = '';

        while ($maxKeys > 0) {
            $limit = min(1000, $maxKeys - $count + 1);
            $rows = $this->after($bucket, $prefix, $cursor)->orderByRaw('name collate "C"')->limit($limit)->get();

            if ($rows->isEmpty()) {
                break;
            }

            $jumped = false;

            foreach ($rows as $row) {
                $position = $delimiter === '' ? false : strpos($row->name, $delimiter, strlen($prefix));
                $common = $position === false ? null : substr($row->name, 0, $position + strlen($delimiter));

                if ($count >= $maxKeys) {
                    $truncated = true;

                    break 2;
                }

                $count++;

                if ($common !== null) {
                    $prefixes[] = $common;
                    $cursor = $next = $common.self::LAST;
                    $jumped = true;

                    break;
                }

                $objects[] = $row->setRelation('bucket', $bucket);
                $cursor = $next = $row->name;
            }

            // A page that was not full and jumped over nothing: the end.
            if (! $jumped && $rows->count() < $limit) {
                break;
            }

            // Enough jumps for one call: the page stops here, truncated when
            // something is left after the last prefix.
            if ($jumped && ++$jumps >= $this->maxPrefixJumps) {
                $truncated = $this->after($bucket, $prefix, $cursor)->exists();

                break;
            }
        }

        return ['objects' => $objects, 'prefixes' => $prefixes, 'truncated' => $truncated, 'next' => $next];
    }

    /**
     * The names of the bucket under the prefix, after the cursor.
     *
     * @return Builder<StorageObject>
     */
    private function after(Bucket $bucket, string $prefix, string $cursor): Builder
    {
        return StorageObject::query()
            ->where('bucket_id', $bucket->id)
            ->when($prefix !== '', static fn ($query) => $query->whereRaw('starts_with(name, ?)', [$prefix]))
            ->when($cursor !== '', static fn ($query) => $query->whereRaw('name collate "C" > ?', [$cursor]));
    }
}
