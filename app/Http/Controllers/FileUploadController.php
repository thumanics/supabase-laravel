<?php

namespace App\Http\Controllers;

use App\Http\Requests\UploadChunkRequest;
use App\Http\Requests\UploadCompleteRequest;
use App\Models\TemporyFile;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Temporary uploads (chunked or single request).
 *
 * Security model:
 *  - chunks and assembled files live on a PRIVATE disk (config/uploads.php),
 *    never on the default/public disk, and no public URL is ever returned;
 *  - every client-supplied identifier is validated by the form requests and
 *    the file on disk is always renamed to a UUID + allow-listed extension;
 *  - chunk count, chunk size and total size are bounded, and the real content
 *    is sniffed with finfo before the assembled file is kept;
 *  - exception details are logged server-side only.
 */
class FileUploadController extends Controller
{
    private const CHUNKS_ROOT = 'chunks';

    private const UPLOADS_ROOT = 'uploads';

    /**
     * Upload a file chunk (POST /files/upload-chunk).
     */
    public function uploadChunk(UploadChunkRequest $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $fileIdentifier = (string) $request->validated('fileIdentifier');
        $chunkIndex = (int) $request->validated('chunkIndex');
        $totalChunks = (int) $request->validated('totalChunks');
        $originalName = (string) $request->validated('originalName');
        $extension = $request->safeExtension();
        $chunksDir = self::CHUNKS_ROOT."/{$userId}/{$fileIdentifier}";

        try {
            $disk = $this->disk();
            $chunk = $request->file('file');

            if ($chunkIndex === 0 && $this->pendingFilesLimitReached($userId)) {
                return $this->failure(__('Trop de fichiers en attente de confirmation. Veuillez confirmer ou supprimer les fichiers existants.'), 429);
            }

            if (! $this->pendingUploadSlotAvailable($disk, $userId, $fileIdentifier)) {
                return $this->failure(__('Trop de transferts en cours. Veuillez terminer ou annuler les transferts précédents.'), 429);
            }

            $maxTotal = (int) config('uploads.max_total_bytes', 50 * 1024 * 1024);
            $chunkSize = (int) $chunk->getSize();

            if ($chunkSize <= 0) {
                return $this->failure(__('Le chunk reçu est vide.'), 422);
            }

            if ($this->receivedBytes($disk, $chunksDir, $chunkIndex) + $chunkSize > $maxTotal) {
                $disk->deleteDirectory($chunksDir);

                return $this->failure(__('Le fichier dépasse la taille maximale autorisée.'), 413);
            }

            $this->storeStream($disk, $chunk->getRealPath(), "{$chunksDir}/chunk_{$chunkIndex}");

            Log::info("Chunk {$chunkIndex}/{$totalChunks} received", [
                'user_id' => $userId,
                'file_identifier' => $fileIdentifier,
            ]);

            if (! $this->areAllChunksUploaded($disk, $chunksDir, $totalChunks)) {
                return $this->chunkAccepted($chunkIndex, $totalChunks);
            }

            // Serialise assembly per upload so two concurrent "last chunk"
            // requests cannot assemble (and register) the same file twice.
            [$lock, $acquired] = $this->acquireAssemblyLock($userId, $fileIdentifier);

            if (! $acquired) {
                return $this->chunkAccepted($chunkIndex, $totalChunks, __('Assemblage en cours'));
            }

            try {
                // Re-check under the lock: a concurrent request may already have
                // assembled and removed the chunks.
                if (! $this->areAllChunksUploaded($disk, $chunksDir, $totalChunks)) {
                    return $this->chunkAccepted($chunkIndex, $totalChunks);
                }

                if ($this->pendingFilesLimitReached($userId)) {
                    $disk->deleteDirectory($chunksDir);

                    return $this->failure(__('Trop de fichiers en attente de confirmation. Veuillez confirmer ou supprimer les fichiers existants.'), 429);
                }

                $finalPath = $this->assembleAndStore($disk, $chunksDir, $totalChunks, $userId, $extension, $maxTotal);
            } finally {
                $this->releaseLock($lock);
            }

            if ($finalPath === null) {
                // Content did not match the declared extension (or was empty/too big).
                $disk->deleteDirectory($chunksDir);

                return $this->failure(__("Le contenu du fichier ne correspond pas à son extension ou n'est pas autorisé."), 422);
            }

            $tempFile = TemporyFile::create([
                'user_id' => $userId,
                'original_name' => $originalName,
                // Path relative to the private uploads disk (NOT a URL).
                'path' => $finalPath,
                'type' => $extension,
                'collection' => (string) $request->validated('collection'),
                'hash_field' => $request->validated('hashField'),
                'uploaded_at' => now(),
                'confirmed' => false,
            ]);

            $disk->deleteDirectory($chunksDir);

            Log::info('Chunked upload assembled', [
                'user_id' => $userId,
                'file_identifier' => $fileIdentifier,
                'path' => $finalPath,
                'temporary_file_id' => $tempFile->id,
            ]);

            return response()->json([
                'success' => true,
                'message' => __('Fichier assemblé avec succès'),
                'completed' => true,
                'data' => $tempFile,
            ]);
        } catch (Throwable $e) {
            Log::error('Chunk upload failed', [
                'user_id' => $userId,
                'file_identifier' => $fileIdentifier,
                'chunk_index' => $chunkIndex,
                'exception' => $e,
            ]);

            return $this->failure(__('Une erreur est survenue lors du transfert du fichier.'), 500);
        }
    }

    /**
     * Upload a complete file in a single request (POST /files/upload-complete).
     */
    public function uploadComplete(UploadCompleteRequest $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $file = $request->file('file');
        $originalName = (string) $request->validated('originalName');
        $extension = $request->safeExtension();

        try {
            if ($this->pendingFilesLimitReached($userId)) {
                return $this->failure(__('Trop de fichiers en attente de confirmation. Veuillez confirmer ou supprimer les fichiers existants.'), 429);
            }

            $maxTotal = (int) config('uploads.max_total_bytes', 50 * 1024 * 1024);
            $size = (int) $file->getSize();

            if ($size <= 0 || $size > $maxTotal) {
                return $this->failure(__('Le fichier dépasse la taille maximale autorisée.'), 413);
            }

            if (! $this->mimeMatchesExtension($file->getRealPath(), $extension)) {
                return $this->failure(__("Le contenu du fichier ne correspond pas à son extension ou n'est pas autorisé."), 422);
            }

            $disk = $this->disk();
            $finalPath = $this->finalPath($userId, $extension);

            $this->storeStream($disk, $file->getRealPath(), $finalPath);

            $tempFile = TemporyFile::create([
                'user_id' => $userId,
                'original_name' => $originalName,
                // Path relative to the private uploads disk (NOT a URL).
                'path' => $finalPath,
                'type' => $extension,
                'collection' => (string) $request->validated('collection'),
                'hash_field' => $request->validated('hashField'),
                'uploaded_at' => now(),
                'confirmed' => false,
            ]);

            Log::info('Direct upload stored', [
                'user_id' => $userId,
                'path' => $finalPath,
                'temporary_file_id' => $tempFile->id,
            ]);

            return response()->json([
                'success' => true,
                'message' => __('Fichier uploadé avec succès'),
                'data' => $tempFile,
            ]);
        } catch (Throwable $e) {
            Log::error('Direct upload failed', [
                'user_id' => $userId,
                'exception' => $e,
            ]);

            return $this->failure(__('Une erreur est survenue lors du transfert du fichier.'), 500);
        }
    }

    /**
     * Delete an unconfirmed uploaded file (DELETE /files/{fileId}).
     */
    public function deleteFile(Request $request, int $fileId): JsonResponse
    {
        $userId = (int) $request->user()->id;

        try {
            $tempFile = TemporyFile::where('id', $fileId)
                ->where('user_id', $userId)
                ->where('confirmed', false)
                ->firstOrFail();

            $this->deleteStoredFile($tempFile, $userId);

            $tempFile->delete();

            return response()->json([
                'success' => true,
                'message' => __('Fichier supprimé avec succès'),
            ]);
        } catch (ModelNotFoundException) {
            return $this->failure(__('Fichier introuvable.'), 404);
        } catch (Throwable $e) {
            Log::error('Temporary file deletion failed', [
                'user_id' => $userId,
                'temporary_file_id' => $fileId,
                'exception' => $e,
            ]);

            return $this->failure(__('Erreur lors de la suppression'), 500);
        }
    }

    /**
     * List the current user's unconfirmed uploads (GET /files/user-files).
     */
    public function getUserFiles(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;

        $files = TemporyFile::where('user_id', $userId)
            ->where('confirmed', false)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $files,
        ]);
    }

    // ---------------------------------------------------------------------
    // Storage helpers
    // ---------------------------------------------------------------------

    /**
     * Private disk holding chunks and assembled files.
     */
    private function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    private function diskName(): string
    {
        $name = (string) config('uploads.disk', 'temporaryDirectory');

        if (! is_array(config("filesystems.disks.{$name}"))) {
            $fallback = (string) config('uploads.fallback_disk', 'local');
            Log::warning("Upload disk '{$name}' is not configured, falling back to '{$fallback}'");
            $name = $fallback;
        }

        return $name;
    }

    private function finalPath(int $userId, string $extension): string
    {
        return self::UPLOADS_ROOT."/{$userId}/".Str::uuid().'.'.$extension;
    }

    /**
     * Copy a local file onto the disk through streams (no full read in memory).
     */
    private function storeStream(Filesystem $disk, string $localPath, string $targetPath): void
    {
        $in = @fopen($localPath, 'rb');

        if ($in === false) {
            throw new RuntimeException('Unable to open uploaded file for reading');
        }

        try {
            $written = $disk->writeStream($targetPath, $in);
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }

        if ($written === false) {
            throw new RuntimeException("Unable to write '{$targetPath}' on disk '{$this->diskName()}'");
        }
    }

    /**
     * Bytes already stored for this upload, ignoring the chunk being (re)written.
     */
    private function receivedBytes(Filesystem $disk, string $chunksDir, int $currentIndex): int
    {
        $total = 0;

        foreach ($disk->files($chunksDir) as $path) {
            if (basename($path) === "chunk_{$currentIndex}") {
                continue;
            }

            $total += (int) $disk->size($path);
        }

        return $total;
    }

    private function areAllChunksUploaded(Filesystem $disk, string $chunksDir, int $totalChunks): bool
    {
        $present = [];

        foreach ($disk->files($chunksDir) as $path) {
            $present[basename($path)] = true;
        }

        for ($i = 0; $i < $totalChunks; $i++) {
            if (! isset($present["chunk_{$i}"])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Concatenate the chunks into a local temporary file, sniff its real MIME
     * type, then move it onto the disk.
     *
     * @return string|null Relative path of the stored file, or null when the
     *                     content was rejected (nothing is left on disk then).
     */
    private function assembleAndStore(
        Filesystem $disk,
        string $chunksDir,
        int $totalChunks,
        int $userId,
        string $extension,
        int $maxTotal
    ): ?string {
        $tmp = tempnam(sys_get_temp_dir(), 'smart-upload-');

        if ($tmp === false) {
            throw new RuntimeException('Unable to create the temporary assembly file');
        }

        try {
            $this->concatenateChunks($disk, $chunksDir, $totalChunks, $tmp);

            clearstatcache(true, $tmp);
            $size = (int) filesize($tmp);

            if ($size <= 0 || $size > $maxTotal) {
                Log::warning('Assembled upload rejected on size', ['user_id' => $userId, 'size' => $size]);

                return null;
            }

            if (! $this->mimeMatchesExtension($tmp, $extension)) {
                Log::warning('Assembled upload rejected on MIME sniffing', [
                    'user_id' => $userId,
                    'extension' => $extension,
                    'sniffed_mime' => $this->sniffMime($tmp),
                ]);

                return null;
            }

            $finalPath = $this->finalPath($userId, $extension);
            $this->storeStream($disk, $tmp, $finalPath);

            return $finalPath;
        } finally {
            @unlink($tmp);
        }
    }

    private function concatenateChunks(Filesystem $disk, string $chunksDir, int $totalChunks, string $target): void
    {
        $out = fopen($target, 'wb');

        if ($out === false) {
            throw new RuntimeException('Unable to open the temporary assembly file for writing');
        }

        try {
            for ($i = 0; $i < $totalChunks; $i++) {
                $in = $disk->readStream("{$chunksDir}/chunk_{$i}");

                if (! is_resource($in)) {
                    throw new RuntimeException("Chunk {$i} is missing or unreadable");
                }

                try {
                    if (stream_copy_to_stream($in, $out) === false) {
                        throw new RuntimeException("Unable to copy chunk {$i}");
                    }
                } finally {
                    fclose($in);
                }
            }
        } finally {
            fclose($out);
        }
    }

    // ---------------------------------------------------------------------
    // Content validation
    // ---------------------------------------------------------------------

    private function sniffMime(string $path): ?string
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            return null;
        }

        try {
            $mime = finfo_file($finfo, $path);
        } finally {
            finfo_close($finfo);
        }

        if (! is_string($mime) || $mime === '') {
            return null;
        }

        return strtolower(trim(explode(';', $mime)[0]));
    }

    /**
     * True when the sniffed MIME type belongs to the family expected for the
     * extension and is not on the deny list.
     */
    private function mimeMatchesExtension(string $path, string $extension): bool
    {
        $mime = $this->sniffMime($path);

        if ($mime === null) {
            return false;
        }

        $denied = array_map('strtolower', (array) config('uploads.denied_mimes', []));

        if (in_array($mime, $denied, true)) {
            return false;
        }

        $expected = array_map('strtolower', (array) config("uploads.extension_mimes.{$extension}", []));

        foreach ($expected as $pattern) {
            if ($pattern === $mime) {
                return true;
            }

            if (str_ends_with($pattern, '/*') && str_starts_with($mime, substr($pattern, 0, -1))) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------------
    // Abuse guards
    // ---------------------------------------------------------------------

    private function pendingFilesLimitReached(int $userId): bool
    {
        $limit = (int) config('uploads.max_pending_files', 50);

        if ($limit <= 0) {
            return false;
        }

        return TemporyFile::where('user_id', $userId)
            ->where('confirmed', false)
            ->count() >= $limit;
    }

    /**
     * Bound the number of unfinished chunked uploads per user, purging
     * abandoned ones before refusing.
     */
    private function pendingUploadSlotAvailable(Filesystem $disk, int $userId, string $fileIdentifier): bool
    {
        $limit = (int) config('uploads.max_pending_chunk_uploads', 10);

        if ($limit <= 0) {
            return true;
        }

        $userRoot = self::CHUNKS_ROOT."/{$userId}";
        $dirs = $disk->directories($userRoot);

        if (in_array($fileIdentifier, array_map('basename', $dirs), true) || count($dirs) < $limit) {
            return true;
        }

        $this->purgeAbandonedChunkDirectories($disk, $dirs);

        return count($disk->directories($userRoot)) < $limit;
    }

    /**
     * @param  list<string>  $dirs
     */
    private function purgeAbandonedChunkDirectories(Filesystem $disk, array $dirs): void
    {
        $ttlSeconds = max(1, (int) config('uploads.chunk_ttl_minutes', 120)) * 60;
        $cutoff = time() - $ttlSeconds;

        foreach ($dirs as $dir) {
            $newest = 0;

            foreach ($disk->files($dir) as $file) {
                $newest = max($newest, (int) $disk->lastModified($file));
            }

            if ($newest < $cutoff) {
                $disk->deleteDirectory($dir);
            }
        }
    }

    /**
     * @return array{0: Lock|null, 1: bool} The lock (null when the cache store
     *                                      cannot lock) and whether assembly may proceed.
     */
    private function acquireAssemblyLock(int $userId, string $fileIdentifier): array
    {
        try {
            $lock = Cache::lock("uploads:assemble:{$userId}:{$fileIdentifier}", 120);

            return [$lock, (bool) $lock->get()];
        } catch (Throwable $e) {
            Log::warning('Assembly lock unavailable, proceeding without it', ['exception' => $e]);

            return [null, true];
        }
    }

    private function releaseLock(?Lock $lock): void
    {
        if ($lock === null) {
            return;
        }

        try {
            $lock->release();
        } catch (Throwable $e) {
            Log::warning('Assembly lock release failed', ['exception' => $e]);
        }
    }

    // ---------------------------------------------------------------------
    // Deletion
    // ---------------------------------------------------------------------

    /**
     * Remove the stored file behind a TemporyFile row. Handles both the new
     * relative paths and legacy rows that stored a public URL.
     */
    private function deleteStoredFile(TemporyFile $tempFile, int $userId): void
    {
        $path = (string) $tempFile->path;

        if ($path === '' || str_contains($path, '..') || str_contains($path, '\\')) {
            Log::warning('Refusing to delete temporary file with suspicious path', ['temporary_file_id' => $tempFile->id]);

            return;
        }

        if (Str::startsWith($path, ['http://', 'https://'])) {
            // Legacy rows (created before hardening): public URL of
            // temp/uploads/{user}/{file} on the default disk.
            $urlPath = (string) (parse_url($path, PHP_URL_PATH) ?: '');
            $parts = explode('/', trim($urlPath, '/'));
            array_shift($parts);
            $relative = implode('/', $parts);

            if (! Str::startsWith($relative, "temp/uploads/{$userId}/")) {
                Log::warning('Refusing to delete legacy temporary file outside the user directory', ['temporary_file_id' => $tempFile->id]);

                return;
            }

            $legacyDisk = Storage::disk((string) config('filesystems.default'));

            if ($legacyDisk->exists($relative)) {
                $legacyDisk->delete($relative);
            }

            return;
        }

        if (! Str::startsWith($path, self::UPLOADS_ROOT."/{$userId}/")) {
            Log::warning('Refusing to delete temporary file outside the user directory', ['temporary_file_id' => $tempFile->id]);

            return;
        }

        $disk = $this->disk();

        if ($disk->exists($path)) {
            $disk->delete($path);
        }
    }

    // ---------------------------------------------------------------------
    // Responses
    // ---------------------------------------------------------------------

    private function chunkAccepted(int $chunkIndex, int $totalChunks, ?string $message = null): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message ?? __('Chunk :index/:total reçu', ['index' => $chunkIndex, 'total' => $totalChunks]),
            'completed' => false,
            'progress' => round(($chunkIndex + 1) / $totalChunks * 100, 2),
        ]);
    }

    private function failure(string $message, int $status): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], $status);
    }
}
