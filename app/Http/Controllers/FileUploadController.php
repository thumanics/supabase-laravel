<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseServer;
use App\Models\TemporyFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FileUploadController extends Controller
{
    /**
     * Upload a file chunk
     */
    public function uploadChunk(Request $request)
    {
        // Augmenter les limites pour les uploads volumineux
        set_time_limit(600);
        ini_set('max_execution_time', 600);
        ini_set('memory_limit', '512M');

        $request->validate([
            'file' => 'required|file',
            'chunkIndex' => 'required|integer',
            'totalChunks' => 'required|integer',
            'fileIdentifier' => 'required|string',
            'originalName' => 'required|string',
            'collection' => 'required|string',
            'hashField' => 'nullable|string',
        ]);

        $userId = $request->user()->id;
        $fileIdentifier = $request->input('fileIdentifier');
        $chunkIndex = $request->input('chunkIndex');
        $totalChunks = $request->input('totalChunks');
        $originalName = $request->input('originalName');
        $collection = $request->input('collection');
        $hashField = $request->input('hashField');

        try {
            $defaultDisk = config('filesystems.default');

            // Créer un répertoire temporaire pour les chunks
            $chunksDir = "temp/chunks/{$userId}/{$fileIdentifier}";

            // Sauvegarder le chunk
            $chunkFile = $request->file('file');
            $chunkPath = "{$chunksDir}/chunk_{$chunkIndex}";

            Storage::disk($defaultDisk)->put($chunkPath, file_get_contents($chunkFile->getRealPath()));

            Log::info("Chunk {$chunkIndex}/{$totalChunks} uploadé pour {$fileIdentifier}");

            // Si tous les chunks sont uploadés, assembler le fichier
            if ($this->areAllChunksUploaded($defaultDisk, $chunksDir, $totalChunks)) {
                $finalPath = $this->assembleChunks($defaultDisk, $chunksDir, $totalChunks, $userId, $originalName);

                // Enregistrer dans TemporyFile
                $tempFile = TemporyFile::create([
                    'user_id' => $userId,
                    'original_name' => $originalName,
                    'path' => Storage::disk($defaultDisk)->url($finalPath),
                    'type' => pathinfo($originalName, PATHINFO_EXTENSION),
                    'collection' => $collection,
                    'hash_field' => $hashField,
                    'uploaded_at' => now(),
                    'confirmed' => false,
                ]);

                // Nettoyer les chunks
                Storage::disk($defaultDisk)->deleteDirectory($chunksDir);

                return response()->json([
                    'success' => true,
                    'message' => 'Fichier assemblé avec succès',
                    'completed' => true,
                    'data' => $tempFile,
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => "Chunk {$chunkIndex}/{$totalChunks} reçu",
                'completed' => false,
                'progress' => round(($chunkIndex + 1) / $totalChunks * 100, 2),
            ]);

        } catch (\Exception $e) {
            Log::error('Erreur lors de l\'upload du chunk: '.$e->getMessage(), [
                'exception' => $e,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de l\'upload du chunk: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Check if all chunks are uploaded
     */
    private function areAllChunksUploaded(string $disk, string $chunksDir, int $totalChunks): bool
    {
        $uploadedChunks = 0;

        for ($i = 0; $i < $totalChunks; $i++) {
            if (Storage::disk($disk)->exists("{$chunksDir}/chunk_{$i}")) {
                $uploadedChunks++;
            }
        }

        return $uploadedChunks === $totalChunks;
    }

    /**
     * Assemble all chunks into a single file
     */
    private function assembleChunks(string $disk, string $chunksDir, int $totalChunks, int $userId, string $originalName): string
    {
        $extension = pathinfo($originalName, PATHINFO_EXTENSION);
        $fileName = Str::uuid().'.'.$extension;
        $finalPath = "temp/uploads/{$userId}/{$fileName}";

        // Créer un fichier temporaire local pour assembler les chunks
        $tempLocalFile = storage_path('app/temp_assembly/'.$fileName);
        $tempDir = dirname($tempLocalFile);

        if (! file_exists($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $handle = fopen($tempLocalFile, 'wb');

        try {
            for ($i = 0; $i < $totalChunks; $i++) {
                $chunkPath = "{$chunksDir}/chunk_{$i}";
                $chunkContent = Storage::disk($disk)->get($chunkPath);
                fwrite($handle, $chunkContent);
            }
        } finally {
            fclose($handle);
        }

        // Uploader le fichier assemblé vers le stockage
        Storage::disk($disk)->put($finalPath, file_get_contents($tempLocalFile));

        // Nettoyer le fichier temporaire local
        @unlink($tempLocalFile);

        Log::info("Fichier assemblé avec succès: {$finalPath}");

        return $finalPath;
    }

    /**
     * Upload a complete file (fallback for non-chunked upload)
     */
    public function uploadComplete(Request $request)
    {
        // Augmenter les limites pour les uploads volumineux
        set_time_limit(600);
        ini_set('max_execution_time', 600);
        ini_set('memory_limit', '512M');

        $request->validate([
            'file' => 'required|file|mimes:pdf|max:'.config('app.media', 10240),
            'originalName' => 'required|string',
            'collection' => 'required|string',
            'hashField' => 'nullable|string',
        ]);

        $userId = $request->user()->id;
        $file = $request->file('file');
        $originalName = $request->input('originalName');
        $collection = $request->input('collection');
        $hashField = $request->input('hashField');

        try {
            $defaultDisk = config('filesystems.default');
            $extension = $file->getClientOriginalExtension();
            $fileName = Str::uuid().'.'.$extension;
            $filePath = "temp/uploads/{$userId}/{$fileName}";

            // Sauvegarder le fichier
            Storage::disk($defaultDisk)->put($filePath, file_get_contents($file->getRealPath()));

            // Enregistrer dans TemporyFile
            $tempFile = TemporyFile::create([
                'user_id' => $userId,
                'original_name' => $originalName,
                'path' => Storage::disk($defaultDisk)->url($filePath),
                'type' => $extension,
                'collection' => $collection,
                'hash_field' => $hashField,
                'uploaded_at' => now(),
                'confirmed' => false,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Fichier uploadé avec succès',
                'data' => $tempFile,
            ]);

        } catch (\Exception $e) {
            Log::error('Erreur lors de l\'upload du fichier: '.$e->getMessage(), [
                'exception' => $e,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de l\'upload: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete an uploaded file
     */
    public function deleteFile(Request $request, int $fileId)
    {
        $userId = $request->user()->id;

        try {
            $tempFile = TemporyFile::where('id', $fileId)
                ->where('user_id', $userId)
                ->where('confirmed', false)
                ->firstOrFail();

            // Supprimer le fichier du stockage
            $parsedUrl = parse_url($tempFile->path);
            if (isset($parsedUrl['path'])) {
                $pathParts = explode('/', trim($parsedUrl['path'], '/'));
                array_shift($pathParts); // Remove bucket/domain part
                $relPath = implode('/', $pathParts);

                $defaultDisk = config('filesystems.default');
                if (Storage::disk($defaultDisk)->exists($relPath)) {
                    Storage::disk($defaultDisk)->delete($relPath);
                }
            }

            // Supprimer l'entrée de la base de données
            $tempFile->delete();

            return response()->json([
                'success' => true,
                'message' => 'Fichier supprimé avec succès',
            ]);

        } catch (\Exception $e) {
            Log::error('Erreur lors de la suppression du fichier: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la suppression',
            ], 500);
        }
    }

    /**
     * Get all uploaded files for the current user
     */
    public function getUserFiles(Request $request)
    {
        $userId = $request->user()->id;

        $files = TemporyFile::where('user_id', $userId)
            ->where('confirmed', false)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $files,
        ]);
    }
}
