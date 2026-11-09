<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Support\ObjectStore;

/**
 * Removes the orphan objects of the buckets whose files must be attached to
 * an entity (Concerns\HasStorageObjects): an object of such a bucket that no
 * active link references, uploaded or detached more than N hours ago
 * (`supabase-storage.links.orphan_ttl_hours`), is deleted with its bytes.
 * Only the buckets listed in `supabase-storage.links.pruned_buckets` (or
 * passed with --bucket) are scanned: a bucket browsed as a file explorer
 * holds objects nobody links, which must stay. Schedule it hourly.
 */
class PruneOrphanObjectsCommand extends Command
{
    protected $signature = 'storage:prune-orphans
        {--bucket=* : Bucket id(s) to scan instead of supabase-storage.links.pruned_buckets}
        {--hours= : Age in hours since upload / detach (default: supabase-storage.links.orphan_ttl_hours)}
        {--dry-run : List the orphans without deleting them}';

    /** @var list<string> */
    protected $aliases = ['supabase-storage:prune-orphans'];

    protected $description = 'Delete the storage objects no entity links any more (bucket, path), older than the configured age';

    public function handle(ObjectStore $store): int
    {
        $buckets = $this->buckets();

        if ($buckets === []) {
            $this->info('No bucket to scan: set supabase-storage.links.pruned_buckets or pass --bucket.');

            return self::SUCCESS;
        }

        $hours = $this->option('hours');
        $hours = is_string($hours) && $hours !== '' ? (int) $hours : (int) config('supabase-storage.links.orphan_ttl_hours', 24);
        $cutoff = Carbon::now()->subHours(max(0, $hours));
        $dryRun = (bool) $this->option('dry-run');
        $count = 0;

        $store->context()->asService(function () use ($store, $buckets, $cutoff, $dryRun, &$count): void {
            $this->orphans($buckets, $cutoff)
                ->orderBy('id')
                ->chunkById(200, function (Collection $objects) use ($store, $dryRun, &$count): void {
                    /** @var Collection<int, StorageObject> $objects */
                    foreach ($objects as $object) {
                        $this->line("orphan: {$object->bucket_id}/{$object->name}");
                    }

                    $count += $dryRun ? $objects->count() : $store->delete($objects)->count();
                });
        });

        $this->info($dryRun ? "{$count} orphan object(s) found." : "{$count} orphan object(s) removed.");

        return self::SUCCESS;
    }

    /**
     * Objects of the buckets with no active link, whose last event (upload or
     * last detach) is older than the cutoff.
     *
     * @param  list<string>  $buckets
     * @return Builder<StorageObject>
     */
    private function orphans(array $buckets, Carbon $cutoff): Builder
    {
        return StorageObject::query()
            ->whereIn('bucket_id', $buckets)
            ->where('created_at', '<', $cutoff)
            ->whereDoesntHave('links', static fn (Builder $query): Builder => $query->whereNull('detached_at'))
            ->whereDoesntHave('links', static fn (Builder $query): Builder => $query->where('detached_at', '>=', $cutoff));
    }

    /**
     * @return list<string>
     */
    private function buckets(): array
    {
        $option = array_values(array_filter(array_map('strval', (array) $this->option('bucket')), static fn (string $id): bool => $id !== ''));

        if ($option !== []) {
            return $option;
        }

        return array_values(array_filter(array_map('strval', (array) config('supabase-storage.links.pruned_buckets', [])), static fn (string $id): bool => $id !== ''));
    }
}
