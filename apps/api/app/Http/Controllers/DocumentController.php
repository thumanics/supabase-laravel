<?php

namespace App\Http\Controllers;

use App\Http\Requests\DocumentRequest;
use App\Http\Requests\UpdateFileRequest;
use App\Http\Resources\DocumentCollection;
use App\Http\Resources\DocumentResource;
use App\Jobs\ProcessDocumentUploads;
use App\Models\Document;
use App\Models\JobStatus;
use App\Notifications\JobStatusUpdatedNotification;
use App\Policies\DocumentPolicy;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Orion\Http\Controllers\Controller;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class DocumentController extends Controller
{
    protected $policy = DocumentPolicy::class;

    /**
     * Used to store the original locale for restoration.
     *
     * @var string|null
     */
    protected $originalLocale = null;

    protected $model = Document::class;

    protected $request = DocumentRequest::class;

    protected $resource = DocumentResource::class;

    protected $collectionResource = DocumentCollection::class;

    public function keyName(): string
    {
        return 'slug';
    }

    public function limit(): int
    {
        return config('app.limit_pagination');
    }

    public function maxLimit(): int
    {
        return config('app.max_pagination');
    }

    public function searchableBy(): array
    {
        return ['name', 'description', 'allias_name'];
    }

    /**
     * Base query restricted to the documents owned by the authenticated user.
     * Every custom action in this controller MUST go through this scope so that
     * a document can never be read, replaced or deleted by someone else.
     */
    protected function ownedDocuments(Request $request): Builder
    {
        return $this->model::query()->where('user_id', $request->user()->id);
    }

    /**
     * Ensure the given document belongs to the authenticated user (via DocumentPolicy).
     * Throws ModelNotFoundException so that a foreign document is indistinguishable
     * from a missing one (no existence leak).
     */
    protected function assertOwnedDocument(Request $request, ?Document $document, string $ability): Document
    {
        if (! $document || Gate::forUser($request->user())->denies($ability, $document)) {
            throw (new ModelNotFoundException)->setModel(Document::class);
        }

        return $document;
    }

    protected function buildIndexFetchQuery(Request $request, array $requestedRelations): Builder
    {
        $query = parent::buildIndexFetchQuery($request, $requestedRelations);
        $query->where('documents.user_id', $request->user()->id);

        // Get the first document ID for each alias_name (assuming you want MIN, not MAX)
        $firstIds = DB::table('documents')
            ->where('user_id', $request->user()->id)
            ->select('allias_name', DB::raw('MIN(id) as min_id'))
            ->groupBy('allias_name');

        // Join with the main query to get full records
        $query->joinSub($firstIds, 'first', function ($join) {
            $join->on('documents.id', '=', 'first.min_id');
        });

        return $query;
    }

    public function show(Request $request, ...$args)
    {
        $allias_name = $args[0];
        $documents = $this->ownedDocuments($request)
            ->where('allias_name', $allias_name)
            ->get();

        return $this->getFileInfos($documents);
    }

    public function getFileInfos($documents)
    {
        $media = $documents->map(function ($doc) {
            return $doc->getInfoMedia($doc);
        });
        $medias = $media->collapse()->values()->all();

        return response()->json([
            'data' => [
                'files_info' => $medias,
            ],
        ], 200);
    }

    protected function buildUpdateFetchQuery(Request $request, array $requestedRelations): Builder
    {
        $query = parent::buildUpdateFetchQuery($request, $requestedRelations);
        $query->where('user_id', $request->user()->id);

        return $query;
    }

    protected function buildDestroyQuery(Request $request, array $requestedRelations): Builder
    {
        $query = parent::buildDestroyQuery($request, $requestedRelations);
        $query->where('user_id', $request->user()->id);

        return $query;
    }

    protected function beforeStore(Request $request, $document)
    {
        $document->user_id = $request->user()->id;
        $document->allias_name = $this->randomAliasName();
    }

    /**
     * S'exécute APRES la création pour traiter l'upload des fichiers.
     */
    protected function afterStore(Request $request, $document)
    {
        if ($request->hasFile('files')) {
            $tempFilePaths = [];
            $originalFileNames = [];
            $disk = $request->user()->getFileSystemDefault();

            foreach ($request->file('files') as $file) {
                $path = Storage::disk($disk)->putFile('temporaryDirectory', $file);

                $tempFilePaths[] = $path;
                $originalFileNames[] = $file->getClientOriginalName();
            }

            // LA CORRECTION EST ICI : On passe l'ID du document existant, et c'est tout.
            // On ne passe plus l'objet User, ni le nom, ni la description.
            $job = new ProcessDocumentUploads(
                $tempFilePaths,
                $originalFileNames,
                $document->id,
            );

            // === CONFIGURATION DU JOB AVANT DISPATCH ===
            $jobStatusId = $job->getJobStatusId();
            $jobStatus = JobStatus::find($jobStatusId);
            if ($jobStatus) {
                $jobStatus->user_id = $request->user()->id;
                $jobStatus->status = 'queued'; // S'assurer du statut
                $jobStatus->save();

                Log::info("🎯 Job {$jobStatusId} configured for user {$request->user()->id}");
            }

            // === NOTIFICATION IMMEDIATE ===
            // Notifier IMMEDIATEMENT que le job est créé
            $activeJobs = JobStatus::where('user_id', $request->user()->id)
                ->whereIn('status', ['queued', 'executing'])
                ->latest()
                ->get();

            Log::info("📢 IMMEDIATE notification for user {$request->user()->id} with {$activeJobs->count()} active jobs");
            $request->user()->notify(new JobStatusUpdatedNotification($activeJobs, $request->user()));

            // === DISPATCH DU JOB ===
            $this->dispatch($job);
            Log::info("🚀 Job {$jobStatusId} dispatched to queue");

            $formatted = (new $this->resource($document))
                ->toArray(request());

            return response()->json([
                'message' => __('documents.processing_started'),
                'data' => $formatted,
            ], 202);
        }
    }

    /**
     * Génère un nom de dossier alias aléatoire.
     *
     * @param  int  $length  Longueur souhaitée du nom (défaut : 16)
     */
    public function randomAliasName(): string
    {
        $length = 16;
        // Génère un identifiant aléatoire en base64 et le nettoie
        $random = bin2hex(random_bytes($length / 2));

        // Préfixe optionnel pour indiquer un dossier
        return 'dir_'.$random;
    }

    protected function beforeUpdate(Request $request, $document)
    {
        $document->user_id = $request->user()->id;
    }

    public function update(Request $request, ...$args)
    {
        try {
            $name = $args[0];
            $originalDocument = $this->ownedDocuments($request)
                ->where('allias_name', $name)
                ->first();

            if (! $originalDocument) {
                return response()->json(['message' => 'Document not found'], 404);
            }

            $this->assertOwnedDocument($request, $originalDocument, 'update');

            if ($request->hasFile('files')) {
                $files = $request->file('files');

                // Étape 1 : Cloner le document sans le slug
                $newDocument = $originalDocument->replicate(['slug']);
                $newDocument->user_id = $request->user()->id;
                $newDocument->save();

                // Étape 4 : Attacher les fichiers au nouveau document
                foreach ($files as $file) {
                    // Étape 2 : Assigner l'ID utilisateur au nouveau document
                    $newDocument->user_id = $request->user()->id;

                    $documentName = $file->getClientOriginalName();

                    if (strcmp($documentName, $originalDocument->name) == 0) {
                        $newDocument->name = $originalDocument->name.' - Copie';
                        $newDocument->description = $newDocument->name;
                    } else {
                        $newDocument->name = $documentName;
                        $newDocument->description = $documentName;
                        $newDocument->allias_name = $originalDocument->allias_name;
                    }

                    // Étape 3 : Sauvegarder le nouveau document
                    $newDocument->save();

                    $newDocument->addMedia($file)
                        ->withCustomProperties([
                            'document_id' => $newDocument->id,
                        ])->toMediaCollection('attachments');
                }
            }

            return response()->json([
                'message' => __('documents.created'),
                'data' => new $this->resource($newDocument ?? $originalDocument),
            ], 200);
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'Document not found'], 404);
        } catch (\Exception $e) {
            Log::error('Erreur lors de la mise à jour du document', [
                'user_id' => $request->user()?->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Erreur lors de la mise à jour du document.',
            ], 500);
        }
    }

    public function destroy(Request $request, ...$args)
    {
        try {
            $mediaIdentifier = $args[0];

            DB::beginTransaction();

            if (is_numeric($mediaIdentifier)) {
                $this->deleteByMediaId($request, (int) $mediaIdentifier);
            } else {
                $this->deleteBySlug($request, (string) $mediaIdentifier);
            }

            DB::commit();

            // Récupérer la liste mise à jour
            $updatedList = $this->getUpdatedDocumentsList($request);

            // Modifier la réponse pour inclure le message de succès
            $responseData = json_decode($updatedList->getContent(), true);
            $allData = $responseData['data'];

            return response()->json([
                'message' => __('documents.deleted'),
                'data' => $allData,
            ], 200);
        } catch (ModelNotFoundException $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Document non trouvé',
            ], 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erreur lors de la suppression du document', [
                'user_id' => $request->user()?->id,
                'identifier' => $args[0] ?? null,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Erreur lors de la suppression du document',
            ], 500);
        }
    }

    /**
     * Supprime un document par son ID de média (le média doit appartenir
     * à un document de l'utilisateur connecté).
     */
    private function deleteByMediaId(Request $request, int $mediaId): void
    {
        $media = Media::findOrFail($mediaId);
        $document = $media->model;

        if (! $document instanceof Document) {
            throw (new ModelNotFoundException)->setModel(Document::class);
        }

        $this->assertOwnedDocument($request, $document, 'delete');

        $media->delete();
        $document->delete();
    }

    /**
     * Supprime tous les documents de l'utilisateur ayant le même alias_name
     */
    private function deleteBySlug(Request $request, string $slug): void
    {
        $document = $this->ownedDocuments($request)->where('slug', $slug)->firstOrFail();
        $this->assertOwnedDocument($request, $document, 'delete');

        $documentsWithAlias = $this->ownedDocuments($request)
            ->where('allias_name', $document->allias_name)
            ->get();

        foreach ($documentsWithAlias as $doc) {
            $this->deleteDocumentWithMedia($doc);
        }
    }

    /**
     * Supprime un document avec tous ses médias associés
     */
    private function deleteDocumentWithMedia($document): void
    {
        $mediaItems = $document->getMedia('attachments');

        foreach ($mediaItems as $media) {
            $documentId = $media->getCustomProperty('document_id');

            if ($documentId && (int) $documentId === $document->id) {
                $media->delete();
            }
        }

        $document->delete();
    }

    /**
     * Retourne la liste mise à jour des documents de l'utilisateur
     */
    private function getUpdatedDocumentsList($request)
    {
        $documents = $this->ownedDocuments($request)->get();

        return $this->getFileInfos($documents);
    }

    public function batchDestroy(Request $request): JsonResponse
    {
        $slugs = $request->input('resources', []);

        if (empty($slugs) || ! is_array($slugs)) {
            return response()->json(['message' => 'Aucun document à supprimer.'], 400);
        }

        DB::beginTransaction();

        try {
            foreach ($slugs as $slug) {
                $document = $this->ownedDocuments($request)->where('slug', $slug)->first();

                if ($document && Gate::forUser($request->user())->allows('delete', $document)) {
                    $documentsWithAlias = $this->ownedDocuments($request)
                        ->where('allias_name', $document->allias_name)
                        ->get();

                    foreach ($documentsWithAlias as $doc) {
                        $this->deleteDocumentWithMedia($doc);
                    }
                }
            }

            DB::commit();

            return response()->json([
                'message' => __('documents.deleted'),
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('Erreur suppression en lot', [
                'user_id' => $request->user()?->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Erreur lors de la suppression des documents.',
            ], 500);
        }
    }

    public function updateFile(UpdateFileRequest $request, Media $media): JsonResponse
    {
        try {
            $document = $media->model;
            $disk = $request->user()->getFileSystemDefault();

            // Le média doit être rattaché à un document appartenant à l'utilisateur connecté.
            if (! $document instanceof Document || Gate::forUser($request->user())->denies('update', $document)) {
                return response()->json(['message' => 'Fichier non trouvé.'], 404);
            }

            if (! $request->hasFile('file')) {
                return response()->json(['message' => 'Aucun fichier fourni.'], 400);
            }

            DB::beginTransaction();

            try {
                $file = $request->file('file');
                $fileName = $file->getClientOriginalName();
                $oldMedia = $media;

                // 1. Mettre à jour le document
                $document->name = $fileName;
                $document->description = $fileName;
                $document->save();

                // 2. Ajouter le nouveau fichier
                $newMedia = $document->addMedia($file)
                    ->withCustomProperties([
                        'document_id' => $document->id,
                    ])
                    ->usingName($fileName)
                    ->toMediaCollection('attachments', $disk);

                $newMedia->refresh();

                DB::commit();

                // 3. Supprimer l'ancien fichier physique AFTER commit
                $oldMedia->delete();

                return response()->json([
                    'message' => __('documents.updated'),
                    'data' => new $this->resource($document ?? $newMedia),
                ], 200);
            } catch (\Exception $e) {
                DB::rollBack();
                Log::error('Erreur lors du remplacement du fichier', [
                    'user_id' => $request->user()?->id,
                    'media_id' => $media->id,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);

                return response()->json([
                    'message' => 'Erreur lors du remplacement du fichier.',
                ], 500);
            }
        } catch (\Exception $e) {
            Log::error('Erreur lors de la mise à jour du fichier', [
                'user_id' => $request->user()?->id,
                'media_id' => $media->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Erreur lors de la mise à jour du fichier.',
            ], 500);
        }
    }

    public function serveFile(Request $request, $documentIdentifier, $filename)
    {
        try {
            // Retrouver le document par son slug uniquement, parmi ceux de l'utilisateur connecté
            $document = $this->ownedDocuments($request)
                ->where('slug', (string) $documentIdentifier)
                ->firstOrFail();

            $this->assertOwnedDocument($request, $document, 'view');

            // Retrouver le média spécifique attaché à ce document par son nom de fichier
            $media = $document->getMedia('attachments')
                ->where('file_name', $filename)
                ->first();

            // Si le média n'est pas trouvé dans la base de données, renvoyer une erreur 404
            if (! $media) {
                abort(404, 'Unable to serve file.');
            }

            // Générer la réponse de base à partir de l'objet Media
            $response = $media->toResponse($request);

            // CORS est géré par le middleware HandleCors (config/cors.php) : pas d'en-tête wildcard ici.
            $response->headers->add([
                'Content-Type' => $media->mime_type,
                'Content-Disposition' => 'inline; filename="'.$media->file_name.'"',
                'X-Content-Type-Options' => 'nosniff',
            ]);

            return $response;
        } catch (\Exception $e) {
            Log::error('File serving error', [
                'user_id' => $request->user()?->id,
                'error' => $e->getMessage(),
                'document' => $documentIdentifier,
                'filename' => $filename,
            ]);
            abort(404, 'Unable to serve file.');
        }
    }

    protected function disableLocaleHandling()
    {
        $this->originalLocale = app()->getLocale();
        app()->setLocale('en');
        Carbon::setLocale('en');
    }

    protected function restoreLocaleHandling()
    {
        if (isset($this->originalLocale)) {
            app()->setLocale($this->originalLocale);
            Carbon::setLocale($this->originalLocale);
        }
    }
}
