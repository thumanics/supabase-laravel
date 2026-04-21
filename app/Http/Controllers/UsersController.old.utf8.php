<?php

namespace App\Http\Controllers;

use App\Events\PartnerBlockStatusUpdated;
use App\Helpers\ResponseServer;
use App\Http\Requests\UsersRequest;
use App\Http\Resources\Collections\UsersCollection;
use App\Http\Resources\UsersResource;
use App\Jobs\ProcessUserFiles;
use App\Models\CompteInscription;
use App\Models\Conversation; // Make sure this import is present
use App\Models\User;
use App\Notifications\sendEmailNotification;
use App\Notifications\SendMailAccountApproved;
use App\Notifications\UserBlockedNotification;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Notification;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Orion\Concerns\DisableAuthorization;
use Orion\Http\Controllers\Controller;

class UsersController extends Controller
{
    use DisableAuthorization;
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
     * Generate a secure password that meets the validation requirements:
     * - Exactly 8 characters
     * - At least one uppercase letter
     * - At least one lowercase letter
     * - At least one number
     * - At least one special character
     *
     * @return string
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

        // Fill the remaining 4 characters with random characters from all categories
        $allChars = $uppercase . $lowercase . $numbers . $specialChars;
        for ($i = 0; $i < 4; $i++) {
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
     * @return \Illuminate\Http\JsonResponse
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
     * @return \Illuminate\Http\JsonResponse
     */
    public function userStats()
    {
        // Demandes d'inscription en attente (depuis la table compte_inscriptions)
        $usersInscrits = CompteInscription::count();

        // Utilisateurs avec compte actif (non bloqu├®s, depuis la table users)
        $usersActifs = User::where('is_blocked', false)->count();

        // Utilisateurs supprim├®s (soft deleted, depuis la table users)
        $usersSupprimes = User::onlyTrashed()->count();

        // Utilisateurs bloqu├®s (depuis la table users)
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
     * @return \Illuminate\Http\JsonResponse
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
     * @return \Illuminate\Http\JsonResponse
     */
    public function trashed()
    {
        $perPage = request()->input('per_page', config('app.limit_pagination', 15));
        $search = request()->input('search');

        $query = User::onlyTrashed();

        // Apply search filter if provided
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $users = $query->orderBy('deleted_at', 'desc')->paginate($perPage);

        return response()->json([
            'data' => UsersResource::collection($users),
            'message' => __('user.deleted_users'),
            'pagination' => [
                'current_page' => $users->currentPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'last_page' => $users->lastPage(),
            ],
        ]);
    }

    /**
     * Get all blocked users.
     *
     * @return \Illuminate\Http\JsonResponse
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
     * @return \Illuminate\Http\JsonResponse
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
        $user->blockUser();
        $user->notify(new UserBlockedNotification($user, true));
        $type = 'account_blocked';
        $user->notify(new sendEmailNotification($type, $user, config('app.url_frontend'), $user->getLocale()));
        ResponseServer::logoutSucessforUserBlocked($user);

        $messageContent = __('user.blocked', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
        ]);

        NotificationService::sendNewNotification($messageContent);

        // Notifier tous les partenaires de conversation
        $this->notifyConversationPartners($user, true);

        return response()->json([
            'success' => true,
            'message' => __('user.blocked'),
            'data' => new UsersResource($user),
        ]);
    }

    /**
     * Unblock a user.
     *
     * @return \Illuminate\Http\JsonResponse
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
        $user->unblockUser();
        $user->notify(new UserBlockedNotification($user, false));
        $type = 'unaccount_blocked';
        $user->notify(new sendEmailNotification($type, $user, config('app.url_frontend'), $user->getLocale()));

        if ($user->isBlocked()) {
            ResponseServer::logoutSucessforUserBlocked($user);
        }

        $messageContent = __('user.unblocked', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
        ]);

        NotificationService::sendNewNotification($messageContent);

        // Notifier tous les partenaires de conversation
        $this->notifyConversationPartners($user, false);

        return response()->json([
            'success' => true,
            'message' => __('user.unblocked'),
            'data' => new UsersResource($user),
        ]);
    }

    /**
     * Toggle user block status.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function toggleBlock(string $slug)
    {
        $user = User::where('slug', $slug)->firstOrFail();
        $user->toggleBlock();
        $user->notify(new UserBlockedNotification($user, $user->isBlocked()));

        $type = $user->isBlocked() ? 'account_blocked' : 'unaccount_blocked';
        $user->notify(new sendEmailNotification($type, $user, config('app.url_frontend'), $user->getLocale()));

        $messageContent = $user->isBlocked()
            ? __('user.blocked', ['first_name' => $user->first_name, 'last_name' => $user->last_name])
            : __('user.unblocked', ['first_name' => $user->first_name, 'last_name' => $user->last_name]);
        NotificationService::sendNewNotification($messageContent);

        // Notifier tous les partenaires de conversation
        $this->notifyConversationPartners($user, $user->isBlocked());

        $message = $user->isBlocked() ? __('user.blocked') : __('user.unblocked');

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => new UsersResource($user),
        ]);
    }

    /**
     * @param  Request  $request
     * @param  User  $user
     */
    protected function afterStore($request, $user)
    {
        $generatedPassword = null;

        if (! $request->filled('password')) {
            // Generate a secure password instead of using hardcoded one
            $generatedPassword = $this->generateSecurePassword();
            $user->password = Hash::make($generatedPassword);
        }

        // G├®n├®rer remember_token et marquer l'email comme v├®rifi├® lors de la cr├®ation
        $user->remember_token = Str::random(60);
        $user->email_verified_at = now();
        $user->save();

        if ($request->has('roles')) {
            $roles = is_array($request->roles) ? $request->roles : explode(',', $request->roles);
            $user->syncRoles($roles);
        } else {
            // R├┤le par d├®faut
            $user->assignRole('user');
        }
        if ($request->has('permissions')) {
            $permissions = is_array($request->permissions)
                ? $request->permissions
                : explode(',', $request->permissions);
            $user->syncPermissions($permissions);
        }
        $this->processUploadFile($request, $user);

        // Send email with credentials if password was generated
        if ($generatedPassword) {
            $userName = $user->first_name . ' ' . $user->last_name;
            $locale = $user->getLocale() ?? app()->getLocale();

            Notification::route('mail', $user->email)
                ->notify(new SendMailAccountApproved($userName, $user->email, $generatedPassword, $locale));

            Log::info('New user created with generated password, email sent', [
                'user_id' => $user->id,
                'email' => $user->email,
            ]);
        } else {
            Log::info("User created: {$user->id}");
        }
    }

    /**
     * @param  Request  $request
     * @param  User  $user
     */
    protected function afterUpdate($request, $user)
    {
        // Gestion du pays
        if ($request->has('country_id')) {
            $countryId = $request->country_id;

            // Convertir en null si vide ou 0
            $countryId = ! empty($countryId) ? (int) $countryId : null;

            $user->country_id = $countryId;
            $user->save();
        }

        // Gestion des r├┤les et permissions...
        if ($request->has('roles')) {
            $roles = is_array($request->roles) ? $request->roles : explode(',', $request->roles);
            $user->syncRoles($roles);
        }

        if ($request->has('permissions')) {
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
                $directory = $disk . '/' . $user->media->id;
                if (Storage::disk($disk)->exists($directory)) {
                    Storage::disk($disk)->deleteDirectory($directory);
                }
            } catch (\Exception $e) {
                \Log::error("Erreur lors de la suppression des m├®dias pour l'utilisateur {$user->id}: " . $e->getMessage());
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
        $users = \App\Models\User::with('media')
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
            $storedFileName = $fileName . '_' . time() . '.' . $fileExtension;

            // stockage des fichiers dans le repertoire TemporaryDirectory
            $disk = config('filesystems.default'); // Utilisez le disque par d├®faut
            $temporaryDirectoryDisk = 'temporaryDirectory';
            $tempDirectory = $collection . '/' . $user->id;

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

            ProcessUserFiles::dispatch($user, $collection, $temporaryDirectoryDisk);
            \Log::info("Photo uploaded for user: {$user->id} - Filename: {$storedFileName}");
        }
    }

    /**
     * Notify all conversation partners about the user block status change
     */
    private function notifyConversationPartners(User $user, bool $isBlocked): void
    {
        // R├®cup├®rer toutes les conversations o├╣ l'utilisateur participe
        $conversations = Conversation::whereHas('participants', function ($query) use ($user) {
            $query->where('user_id', $user->id);
        })->get();

        // D├®clencher l'├®v├®nement pour chaque conversation
        foreach ($conversations as $conversation) {
            event(new PartnerBlockStatusUpdated($user, $isBlocked, $conversation));
        }

        Log::info('Notified ' . $conversations->count() . " conversations about user {$user->id} block status change: " . ($isBlocked ? 'blocked' : 'unblocked'));
    }
    /**
     * Get all users with role 'user'.
     *
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function getRepresentants()
    {
        $users = User::role('user')->get();

        return UsersResource::collection($users);
    }
}
