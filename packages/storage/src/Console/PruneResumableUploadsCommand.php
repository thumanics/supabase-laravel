<?php

namespace SupabaseLaravel\Storage\Console;

use Illuminate\Console\Command;
use SupabaseLaravel\Storage\Models\ResumableUpload;
use SupabaseLaravel\Storage\Support\ObjectStore;

/**
 * Removes expired resumable uploads and their parts (schedule it daily).
 */
class PruneResumableUploadsCommand extends Command
{
    protected $signature = 'supabase-storage:prune-uploads';

    protected $description = 'Delete expired resumable (TUS) uploads and their stored parts';

    public function handle(ObjectStore $store): int
    {
        $count = 0;

        ResumableUpload::query()
            ->where('expires_at', '<', now())
            ->orderBy('id')
            ->chunkById(200, function ($uploads) use ($store, &$count): void {
                foreach ($uploads as $upload) {
                    $store->disk()->deleteDirectory($upload->partsDirectory());
                    $upload->delete();
                    $count++;
                }
            });

        $this->info("{$count} expired upload(s) removed.");

        return self::SUCCESS;
    }
}
