<?php

namespace App\Jobs;

use App\Helpers\MediaUrl;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessUserFiles implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $user;

    public $collection;

    public $temporaryDirectoryDisk;

    /**
     * The name of the file of THIS upload in the temporary directory. Without
     * it (a job queued before it existed) every file of the directory is
     * taken, as before; with it, the copies an earlier failed upload left
     * there are never processed instead of the new photo.
     */
    public ?string $fileName;

    public function __construct($user, $collection, $temporaryDirectoryDisk, ?string $fileName = null)
    {
        $this->user = $user;
        $this->collection = $collection;
        $this->temporaryDirectoryDisk = $temporaryDirectoryDisk;
        $this->fileName = $fileName;
        $this->onQueue((string) config('queue.names.files', 'files'));
    }

    public function handle()
    {
        if (! $this->user) {
            return;
        }

        $user = User::find($this->user->id);
        if (! $user) {
            return;
        }

        $tempDirectory = $this->collection.'/'.$user->id;

        try {
            $disk = config('filesystems.default'); // Utilisez le disque par défaut
            $finalPath = "{$this->temporaryDirectoryDisk}/{$tempDirectory}";
            $storage = Storage::disk($disk);
            $temporaryFiles = $this->fileName !== null
                ? [$finalPath.'/'.basename($this->fileName)]
                : $storage->files($finalPath);

            foreach ($temporaryFiles as $filePath) {
                $this->processFile($user, $filePath, $disk);
            }

            // The temporary directory goes with what it held (leftovers of a
            // failed upload included): the media library has its own copy.
            $storage->deleteDirectory($finalPath);

            Log::info("ProcessUserFiles completed for user: {$user->id}");
        } catch (\Exception $e) {
            Log::error("Error in ProcessUserFiles for user {$user->id}: ".$e->getMessage());
            throw $e;
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('ProcessUserFiles failed for user '.($this->user?->id ?? 'unknown').': '.$e->getMessage());
    }

    protected function processFile(User $user, string $filePath, $disk)
    {
        try {
            $filename = basename($filePath);

            // The controller wrote the file on the default disk, under the
            // `temporaryDirectory/` prefix ($this->temporaryDirectoryDisk is
            // that prefix, not a disk name): it is read back from there.
            $media = $user->addMediaFromDisk($filePath, $disk)
                ->usingName(pathinfo($filename, PATHINFO_FILENAME))
                ->usingFileName($filename)
                ->toMediaCollection($this->collection, $disk);

            if ($media && $this->collection === 'profils') {
                // A URL that works now; User::getPhotoAttribute() signs a
                // fresh one each time the photo is read.
                $user->photo = MediaUrl::of($media);
                $user->save();
            }

            return $media;
        } catch (\Exception $e) {
            Log::error("Error processing file {$filePath}: ".$e->getMessage());
            throw $e;
        }
    }
}
