<?php

namespace App\Http\Controllers;

use App\Http\Requests\UsersRequest;
use App\Http\Resources\Collections\UsersCollection;
use App\Http\Resources\UsersResource;
use App\Jobs\ProcessUserFiles;
use App\Models\User;
use App\Notifications\sendEmailNotification;
use App\Policies\UserPolicy;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Orion\Http\Controllers\Controller;
use Orion\Http\Requests\Request as OrionRequest;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Storage\Support\ObjectRef;

class UsersController extends Controller
{
    protected $policy = UserPolicy::class;

    /**
     * The Eloquent model associated with this controller.
     *
     * @var string
     */
    protected $model = User::class;

    /**
     * The resource associated with the model.
     *
     * @var string
     */
    protected $resource = UsersResource::class;

    /**
     * The collection resource associated with the model.
     *
     * @var string
     */
    protected $collectionResource = UsersCollection::class;

    /**
     * The request class for validation.
     *
     * @var string
     */
    protected $request = UsersRequest::class;

    /**
     * Default pagination limit.
     */
    public function limit(): int
    {
        return config('app.limit_pagination');
    }

    /**
     * Maximum pagination limit.
     */
    public function maxLimit(): int
    {
        return config('app.max_pagination');
    }

    /**
     * The attributes that are used for searching.
     */
    public function searchableBy(): array
    {
        return ['first_name', 'last_name', 'email'];
    }

    /**
     * The attributes that are used for filtering.
     */
    public function filterableBy(): array
    {
        return ['first_name', 'last_name', 'email', 'is_blocked', 'created_at'];
    }

    /**
     * The attributes that are used for sorting.
     */
    public function sortableBy(): array
    {
        return ['first_name', 'last_name', 'email', 'created_at', 'is_blocked'];
    }

    /**
     * Relations that may be embedded (`include=` on /api, `select=roles(name)` on /rest/v1).
     */
    public function includes(): array
    {
        return ['roles', 'permissions', 'country'];
    }

    /**
     * The profile photos of a listing (UsersResource: storageObject('photo'),
     * its object and its bucket for the URL) are loaded in three queries
     * before rendering, instead of three per row. Done on the response rather
     * than in the fetch query: Orion unloads every relation that was not
     * requested (`include=`) before the resource renders, and the links must
     * not become an includable relation of /api or /rest/v1.
     *
     * @param  LengthAwarePaginator|Collection<int, Model>  $entities
     */
    public function collectionResponse($entities): ResourceCollection
    {
        $users = $entities instanceof Paginator ? $entities->getCollection() : $entities;
        User::preloadStorageObjects($users);
        // The legacy photo (media library): one query for the page.
        if ($users instanceof Collection) {
            $users->loadMissing('media');
        }

        return parent::collectionResponse($entities);
    }

    public function entityResponse(Model $entity): JsonResource
    {
        User::preloadStorageObjects([$entity]);
        $entity->loadMissing('media');

        return parent::entityResponse($entity);
    }

    /**
     * Generate a secure password that meets the validation requirements:
     * - 16 characters (above the 12-character minimum, AppServiceProvider)
     * - At least one uppercase letter
     * - At least one lowercase letter
     * - At least one number
     * - At least one special character
     */
    private function generateSecurePassword(): string
    {
        $uppercase = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $lowercase = 'abcdefghijklmnopqrstuvwxyz';
        $numbers = '0123456789';
        $specialChars = '!@#$%^&*()_+-=[]{}|,.<>?';

        // Ensure at least one character from each required category
        $password = '';
        $password .= $uppercase[random_int(0, strlen($uppercase) - 1)];
        $password .= $lowercase[random_int(0, strlen($lowercase) - 1)];
        $password .= $numbers[random_int(0, strlen($numbers) - 1)];
        $password .= $specialChars[random_int(0, strlen($specialChars) - 1)];

        // Fill the remaining 12 characters with random characters from all categories
        $allChars = $uppercase.$lowercase.$numbers.$specialChars;
        for ($i = 0; $i < 12; $i++) {
            $password .= $allChars[random_int(0, strlen($allChars) - 1)];
        }

        // Shuffle the password to randomize the position of required characters
        $passwordArray = str_split($password);
        shuffle($passwordArray);

        return implode('', $passwordArray);
    }

    /**
     * Endpoint pour obtenir les statistiques des utilisateurs.
     *
     * @return JsonResponse
     */
    public function stats()
    {
        $startDate = Carbon::now()->subDays(29)->startOfDay(); // Inclut aujourd'hui
        $endDate = Carbon::now()->endOfDay();

        // Donn├®es group├®es par jour : nombre d'utilisateurs cr├®├®s par date
        $dailyUsers = User::selectRaw('DATE(created_at) as date, COUNT(*) as uniqueUsers')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->keyBy('date');

        // Construction du tableau complet avec 0 pour les jours sans inscription
        $historicalData = [];
        for ($date = $startDate; $date->lte($endDate); $date->addDay()) {
            $formattedDate = $date->toDateString();
            $historicalData[] = [
                'date' => $formattedDate,
                'uniqueUsers' => $dailyUsers[$formattedDate]->uniqueUsers ?? 0,
            ];
        }

        return response()->json([
            'historical_data' => $historicalData,
        ]);
    }

    /**
     * Endpoint pour obtenir les statistiques des utilisateurs pour le dashboard.
     *
     * @return JsonResponse
     */
    public function userStats()
    {
        $usersInscrits = 0;

        $usersActifs = User::where('is_blocked', false)->count();

        $usersSupprimes = 0;

        $usersBloques = User::where('is_blocked', true)->count();

        return response()->json([
            'data' => [
                'inscrits' => $usersInscrits,
                'actifs' => $usersActifs,
                'supprimes' => $usersSupprimes,
                'bloques' => $usersBloques,
            ],
        ]);
    }

    /**
     * Get all active users (not blocked).
     *
     * @return JsonResponse
     */
    public function actifs()
    {
        $perPage = request()->input('per_page', config('app.limit_pagination', 15));
        $search = request()->input('search');

        $query = User::where('is_blocked', false);

        // Apply search filter if provided
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $users = $query->orderBy('created_at', 'desc')->paginate($perPage);
        User::preloadStorageObjects($users->getCollection());

        return response()->json([
            'data' => UsersResource::collection($users),
            'message' => __('user.active_users'),
            'pagination' => [
                'current_page' => $users->currentPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'last_page' => $users->lastPage(),
            ],
        ]);
    }

    /**
     * Get all soft deleted users.
     *
     * @return JsonResponse
     */
    public function trashed()
    {
        return response()->json([
            'data' => [],
            'message' => __('user.deleted_users'),
            'pagination' => [
                'current_page' => 1,
                'per_page' => 15,
                'total' => 0,
                'last_page' => 1,
            ],
        ]);
    }

    /**
     * Get all blocked users.
     *
     * @return JsonResponse
     */
    public function bloques()
    {
        $perPage = request()->input('per_page', config('app.limit_pagination', 15));
        $search = request()->input('search');

        $query = User::where('is_blocked', true);

        // Apply search filter if provided
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $users = $query->orderBy('created_at', 'desc')->paginate($perPage);
        User::preloadStorageObjects($users->getCollection());

        return response()->json([
            'data' => UsersResource::collection($users),
            'message' => __('user.blocked_users'),
            'pagination' => [
                'current_page' => $users->currentPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'last_page' => $users->lastPage(),
            ],
        ]);
    }

    /**
     * Block a user.
     *
     * @return JsonResponse
     */
    public function blockUser(string $slug)
    {
        $user = User::where('slug', $slug)->firstOrFail();

        if ($user->isBlocked()) {
            return response()->json([
                'success' => false,
                'message' => __('user.already_blocked'),
            ], 400);
        }
        // Token revocation and notifications: App\Observers\UserObserver.
        $user->blockUser();

        return response()->json([
            'success' => true,
            'message' => __('user.blocked'),
            'data' => new UsersResource($user),
        ]);
    }

    /**
     * Unblock a user.
     *
     * @return JsonResponse
     */
    public function unblockUser(string $slug)
    {
        $user = User::where('slug', $slug)->firstOrFail();

        if (! $user->isBlocked()) {
            return response()->json([
                'success' => false,
                'message' => __('user.not_blocked'),
            ], 400);
        }
        // Notifications: App\Observers\UserObserver.
        $user->unblockUser();

        return response()->json([
            'success' => true,
            'message' => __('user.unblocked'),
            'data' => new UsersResource($user),
        ]);
    }

    /**
     * Toggle user block status.
     *
     * @return JsonResponse
     */
    public function toggleBlock(string $slug)
    {
        $user = User::where('slug', $slug)->firstOrFail();
        // Same effects as blockUser()/unblockUser() (token revocation,
        // notifications): App\Observers\UserObserver.
        $user->toggleBlock();

        $message = $user->isBlocked() ? __('user.blocked') : __('user.unblocked');

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => new UsersResource($user),
        ]);
    }

    private function callerIsAdmin(OrionRequest $request): bool
    {
        return (bool) $request->user()?->hasRole('admin');
    }

    protected function afterStore($request, $user)
    {
        $generatedPassword = null;

        if (! $request->filled('password')) {
            // Generate a secure password instead of using hardcoded one
            $generatedPassword = $this->generateSecurePassword();
            $user->password = Hash::make($generatedPassword);
        }

        // G├®n├®rer remember_token et marquer l'email comme v├®rifi├® lors de la cr├®ation.
        // password, remember_token and email_verified_at are not updatable by the
        // `authenticated` role (column grants, migration add_rls_policies_to_rest_tables):
        // under the rls middleware (/rest/v1) this trusted write runs as the service role.
        $user->remember_token = Str::random(60);
        $user->email_verified_at = now();
        Rls::asService(fn () => $user->save());

        // Only administrators may grant roles/permissions (UserPolicy already limits
        // `create` to admins; this is defence in depth for the update path below).
        if ($this->callerIsAdmin($request) && $request->has('roles')) {
            $roles = is_array($request->roles) ? $request->roles : explode(',', $request->roles);
            $user->syncRoles($roles);
        } else {
            // Rôle par défaut
            $user->assignRole('user');
        }
        if ($this->callerIsAdmin($request) && $request->has('permissions')) {
            $permissions = is_array($request->permissions)
                ? $request->permissions
                : explode(',', $request->permissions);
            $user->syncPermissions($permissions);
        }
        $this->processUploadFile($request, $user);

        if (! $generatedPassword || ! $user instanceof User) {
            Log::info("User created: {$user->id}");

            return null;
        }

        if ($this->sendCredentialsAfterCommit($user, $generatedPassword) === false) {
            return response()->json([
                'message' => __('user.created_mail_failed'),
                'mail_sent' => false,
                'data' => new UsersResource($user->fresh()),
            ], 201);
        }

        return null;
    }

    /**
     * Mails the generated password once the account is COMMITTED, like the
     * notifications of App\Observers\UserObserver: /rest/v1 creates every
     * row of a request in one transaction, and a rolled back account (another
     * row invalid, 422) must not receive credentials that do not exist.
     *
     * A mail failure (queue/SMTP down, sender domain not authenticated...)
     * never turns the creation into a 500: it is logged, and reported to the
     * administrator when the mail leaves within the request (no surrounding
     * transaction, /api/users).
     *
     * @return bool|null whether the mail left; null when it waits for the commit
     */
    private function sendCredentialsAfterCommit(User $user, string $generatedPassword): ?bool
    {
        $sent = null;
        $locale = $user->getLocale();

        DB::afterCommit(function () use ($user, $generatedPassword, $locale, &$sent): void {
            try {
                $user->notify(new sendEmailNotification(
                    'account_created',
                    $user,
                    rtrim((string) config('app.url_frontend'), '/').'/login',
                    $locale,
                    $generatedPassword,
                ));
                $sent = true;

                Log::info('New user created with generated password, email sent', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                ]);
            } catch (\Throwable $e) {
                $sent = false;

                Log::error('New user created but the credentials mail could not be sent', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });

        return $sent;
    }

    /**
     * One save per update, so App\Observers\UserObserver sees one change set
     * and notifies once (the country used to be saved again in afterUpdate).
     *
     * `is_blocked` is not mass assignable (User::$fillable): an administrator
     * may set it on another account (PATCH /api/users/{slug} or
     * /rest/v1/users), like POST /api/users/{slug}/block. Ignored for anybody
     * else and on one's own account. The consequences (token revocation,
     * notifications) follow the column: UserObserver.
     */
    protected function performUpdate(OrionRequest $request, Model $entity, array $attributes): void
    {
        $this->performFill($request, $entity, $this->withPhotoReference($request, $entity, $attributes));

        if ($request->has('country_id')) {
            $countryId = $request->input('country_id');
            // Empty or 0: no country.
            $entity->setAttribute('country_id', ! empty($countryId) ? (int) $countryId : null);
        }

        $blocking = $request->has('is_blocked') && $this->callerIsAdmin($request) && $request->user()?->isNot($entity);

        if ($blocking) {
            $entity->forceFill(['is_blocked' => $request->boolean('is_blocked')]);
        }

        // is_blocked is not updatable by the `authenticated` role (column grants,
        // migration add_rls_policies_to_rest_tables): the administrator's decision,
        // already checked above, is written as the service role under the rls
        // middleware (/rest/v1). A plain profile update stays under the caller's role.
        // Realtime subscriptions of a blocked account: purged with its tokens
        // by App\Actions\Users\HandleBlockStatusChange, whatever the path.
        $blocking ? Rls::asService(fn () => $entity->save()) : $entity->save();
        $this->linkPhotoReference($request, $entity);
    }

    /**
     * @param  User  $entity
     * @param  array<string, mixed>  $attributes
     */
    protected function performStore(OrionRequest $request, Model $entity, array $attributes): void
    {
        $this->performFill($request, $entity, $this->withPhotoReference($request, $entity, $attributes));
        $entity->save();
        $this->linkPhotoReference($request, $entity);
    }

    /**
     * Profile photo sent as a storage object reference `{bucket, path, ...}`
     * (Formly `file` field, mode `storage`; validated by UsersRequest):
     * the `photo` column keeps the object's key `bucket/path` and the
     * reference leaves the mass-assigned attributes (an array is no column
     * value). An explicit null clears the column. An uploaded file (legacy
     * multipart) is untouched: processUploadFile() handles it after save.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function withPhotoReference(OrionRequest $request, Model $entity, array $attributes): array
    {
        if (! $request->has('photo')) {
            return $attributes;
        }

        $ref = ObjectRef::tryFrom($request->input('photo'));

        if ($ref !== null) {
            $entity->setAttribute('photo', $ref->key());
            unset($attributes['photo']);
        } elseif ($request->input('photo') === null) {
            $entity->setAttribute('photo', null);
            unset($attributes['photo']);
        }

        return $attributes;
    }

    /**
     * After the row is saved: attach the referenced object to the user
     * (table storage_object_links, the former photo is detached and becomes
     * an orphan that `storage:prune-orphans` removes), or detach it when the
     * photo was set to null. Runs in the store / update transaction of
     * Orion: a reference refused by the linker (defence in depth, the Form
     * Request already validated it) rolls the whole write back.
     */
    private function linkPhotoReference(OrionRequest $request, Model $entity): void
    {
        if (! $entity instanceof User || ! $request->has('photo')) {
            return;
        }

        $value = $request->input('photo');
        $ref = ObjectRef::tryFrom($value);

        if ($ref !== null) {
            $entity->syncStorageObjects('photo', [$ref], $request->user());
        } elseif ($value === null) {
            $entity->detachStorageObjects('photo');
        }
    }

    /**
     * @param  OrionRequest  $request
     * @param  User  $user
     */
    protected function afterUpdate($request, $user)
    {
        // Roles and permissions: a user may update their own profile (UserPolicy),
        // but never their own privileges. Silently ignored for non-admin callers.
        if ($this->callerIsAdmin($request) && $request->has('roles')) {
            $roles = is_array($request->roles) ? $request->roles : explode(',', $request->roles);
            $user->syncRoles($roles);
        }

        if ($this->callerIsAdmin($request) && $request->has('permissions')) {
            $permissions = is_array($request->permissions)
                ? $request->permissions
                : explode(',', $request->permissions);
            $user->syncPermissions($permissions);
        }

        $this->processUploadFile($request, $user);
        \Log::info("User updated: {$user->id}");
    }

    /**
     * Met ├á jour le pays de l'utilisateur
     */
    protected function updateUserCountry($user, $countryData)
    {

        if ($countryData === 'undefined' || $countryData === 'null') {
            $user->country()->dissociate();
            $user->save();

            return;
        }
        // Si c'est un objet/tableau avec ID
        if (is_array($countryData) && isset($countryData['id'])) {
            $countryId = $countryData['id'];
        }
        // Si c'est directement l'ID
        elseif (is_numeric($countryData)) {
            $countryId = $countryData;
        }
        // Si c'est un objet JSON stringifi├®
        elseif (is_string($countryData)) {
            $decoded = json_decode($countryData, true);
            $countryId = $decoded['id'] ?? null;
        } else {
            $countryId = null;
        }

        if ($countryId) {
            $user->country()->associate($countryId);
            $user->save();
        } elseif ($countryData === null) {
            // Pour retirer le pays
            $user->country()->dissociate();
            $user->save();
        }
    }

    public function keyName(): string
    {
        return 'slug';
    }

    /**
     * @param  Request  $request
     * @param  User  $user
     */
    protected function beforeDestroy($request, $user)
    {
        $disk = 'profils';

        // V├®rifier si l'utilisateur a des m├®dias associ├®s
        if ($user->media) {
            try {
                // Supprimer tous les fichiers associ├®s au m├®dia
                $user->media->delete(); // Cela d├®clenchera aussi la suppression physique si configur├®

                // Optionnel : Supprimer le r├®pertoire parent s'il est vide
                $directory = $disk.'/'.$user->media->id;
                if (Storage::disk($disk)->exists($directory)) {
                    Storage::disk($disk)->deleteDirectory($directory);
                }
            } catch (\Exception $e) {
                \Log::error("Erreur lors de la suppression des m├®dias pour l'utilisateur {$user->id}: ".$e->getMessage());
            }
        }
        \Log::info("User updated: {$user->id}");
    }

    /**
     * @param  Request  $request
     * @param  User  $user
     */
    protected function beforeBatchDestroy($request): void
    {
        $disk = 'profils';

        // R├®cup├¿re les IDs des utilisateurs ├á supprimer depuis la requ├¬te
        $userIds = $request->input('resources', []);

        if (empty($userIds)) {
            return;
        }

        // Charge les utilisateurs avec leurs m├®dias en une seule requ├¬te
        $users = User::with('media')
            ->whereIn('id', $userIds)
            ->get();

        foreach ($users as $user) {
            if ($user->media) {
                try {
                    // Supprime le m├®dia et les fichiers associ├®s
                    $mediaId = $user->media->id;
                    $user->media->delete();

                    // Supprime le r├®pertoire associ├®
                    $directory = "{$disk}/{$mediaId}";
                    if (Storage::disk($disk)->exists($directory)) {
                        Storage::disk($disk)->deleteDirectory($directory);
                    }

                    \Log::info("M├®dia supprim├® pour l'utilisateur", ['user_id' => $user->id]);
                } catch (\Exception $e) {
                    \Log::error('├ëchec de la suppression des m├®dias', [
                        'user_id' => $user->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    public function processUploadFile($request, $user)
    {
        if ($request->hasFile('photo')) {
            // Get the file from the request
            $file = $request->file('photo');
            $collection = 'profils';

            // Generate a unique name for the file
            $originalName = $file->getClientOriginalName();
            $fileName = pathinfo($originalName, PATHINFO_FILENAME);
            $fileExtension = $file->getClientOriginalExtension();
            $storedFileName = $fileName.'_'.time().'.'.$fileExtension;

            // stockage des fichiers dans le repertoire TemporaryDirectory
            $disk = config('filesystems.default'); // Utilisez le disque par d├®faut
            $temporaryDirectoryDisk = 'temporaryDirectory';
            $tempDirectory = $collection.'/'.$user->id;

            $finalPath = "{$temporaryDirectoryDisk}/{$tempDirectory}";
            $storage = Storage::disk($disk);

            // Pr├®parer le stockage
            // Storage::disk($temporaryDirectoryDisk)->makeDirectory($tempDirectory);
            $storage->makeDirectory($finalPath);

            // Store the file content, not just the filename
            $result = $storage->putFileAs(
                $finalPath,
                $file,
                $storedFileName
            );

            ProcessUserFiles::dispatch($user, $collection, $temporaryDirectoryDisk, $storedFileName);
            \Log::info("Photo uploaded for user: {$user->id} - Filename: {$storedFileName}");
        }
    }

    /**
     * Get all users with role 'user'.
     *
     * @return AnonymousResourceCollection
     */
    public function getRepresentants()
    {
        $users = User::role('user')->get();
        User::preloadStorageObjects($users);

        return UsersResource::collection($users);
    }
}
