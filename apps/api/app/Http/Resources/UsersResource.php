<?php

namespace App\Http\Resources;

use App\Http\Resources\Collections\PermissionsCollection;
use App\Http\Resources\Collections\RolesCollection;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\Resources\Json\JsonResource;

class UsersResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        $dataNotifications = $this->getDataNotification();
        $preferred_language = $this->getPreferredLanguageUser();
        // Photo attached as a storage object (packages/storage, users.photo
        // = bucket/path): its download URL, and the reference the Formly
        // `file` field (mode `storage`) reads back. Legacy media photo
        // otherwise. Links, object and bucket are preloaded for a listing by
        // UsersController (User::preloadStorageObjects): no query per row.
        $photoObject = $this->resource instanceof User ? $this->resource->storageObject('photo') : null;

        $bannedUntil = $this->dateOf('banned_until');
        $invitedAt = $this->dateOf('invited_at');

        $data = [
            'id' => $this->id,
            'slug' => $this->slug,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'roles' => $this->getRoles(),
            'roles_display' => $this->getRolesDisplayString(),
            'permissions' => $this->getAllPermissions(),
            'permissions_display' => $this->getPermissionsDisplayString(),
            'email' => $this->email,
            'email_verified_at' => (bool) $this->email_verified_at,
            'confirmed' => (bool) $this->confirmed,
            'is_blocked' => (bool) $this->is_blocked,
            // packages/auth: end of a temporary ban still running (null once
            // the date is past), invitation state.
            'banned_until' => $bannedUntil?->isFuture() ? $bannedUntil->toIso8601String() : null,
            'invited_at' => $invitedAt?->toIso8601String(),
            'invitation_status' => $invitedAt === null ? null : ($this->resource->getAttribute('email_verified_at') === null ? 'invited' : 'accepted'),
            'otp_enabled' => (bool) $this->otp_enabled,
            'photo' => $photoObject?->url() ?? $this->photo,
            'photo_ref' => $photoObject?->toRef()->toArray(),
            'birthday' => $this->birthday?->format(__('dateformat.datekey')),
            'phone' => $this->phone,
            'preferred_language' => $preferred_language,
            'languages' => $this->getAllLanguagesFormatted(),
            'available_countries' => CountryResource::collection($this->getCountriesWithUsers()),
            'unreadnotificationcount' => $dataNotifications['unreadnotificationcount'],
            'recent_unread_list' => $dataNotifications['recent_unread_list'],
            'session_user_second' => $this->session_user_second,
        ];
        // Si c'est une requête GET et que l'URL contient un ID (show)
        if ($request->isMethod('get') && $request->route('user')) {

            return [
                'message' => __('user.show'),
                'data' => $data,
            ];
        }
        // Si c'est POST, PATCH ou DELETE
        elseif ($request->isMethod('post') || $request->isMethod('put') || $request->isMethod('patch') || $request->isMethod('delete')) {
            if (strpos($request->getPathInfo(), 'search') === false) {
                // (anchored on the route suffix so a slug starting with "block" is not caught)
                $isBlockAction = preg_match('#/users/[^/]+/(block|unblock|toggle-block)/?$#', $request->getPathInfo()) === 1;

                // A block/unblock is a POST too: it must not be reported as
                // "User created successfully." The author's notifications and
                // the activity log entry are written by App\Observers\UserObserver
                // (nothing is written to the database while rendering).
                $messageContent = $isBlockAction
                    ? ($this->is_blocked ? __('user.blocked') : __('user.unblocked'))
                    : $this->successMessage($request);

                return [
                    'message' => $messageContent,
                    'data' => $data,
                ];
            }
        }

        // Par défaut (GET index, search, etc.)
        return $data;
    }

    private function dateOf(string $attribute): ?CarbonInterface
    {
        $value = $this->resource instanceof User ? $this->resource->getAttribute($attribute) : null;

        return $value instanceof CarbonInterface ? $value : null;
    }

    private function successMessage($request): string
    {
        switch ($request->method()) {
            case 'POST':
                return __('user.created');
            case 'PATCH':
                return __('user.updated');
            case 'PUT':
                return __('user.updated');
            case 'DELETE':
                return __('user.deleted');
            default:
                return '';
        }
    }

    public function getRoles()
    {
        $originalResponse = new RolesCollection($this->roles);

        $responseArray = $originalResponse->toArray(request());

        return $responseArray['data'];
    }

    public function getAllPermissions()
    {

        $originalResponse = new PermissionsCollection($this->permissions);

        // Extraire les données de la collection et les restructurer
        $responseArray = $originalResponse->toArray(request());

        return $responseArray['data'];
    }

    public function getDataNotification(): array
    {
        $unreadnotificationcount = $this->unreadNotifications()->count();
        // 1. Les 5 dernières notifications non lues de l'utilisateur
        $recentUnreadNotifications = $this->unreadNotifications()
            ->latest() // Raccourci pour orderBy('created_at', 'desc')
            ->take(5)
            ->get();
        $formattedRecentUnread = NotificationResource::collection($recentUnreadNotifications)->resolve();
        $data = [
            'unreadnotificationcount' => $unreadnotificationcount, // Le nouveau total
            'recent_unread_list' => $formattedRecentUnread,
        ];

        return $data;
    }

    /**
     * Get roles as a comma-separated display string.
     */
    public function getRolesDisplayString(): string
    {
        return $this->roles->pluck('display_name')->filter()->implode(', ') ?: '-';
    }

    /**
     * Get permissions as a comma-separated display string.
     */
    public function getPermissionsDisplayString(): string
    {
        return $this->permissions->map(function ($permission) {
            return __('permissions.'.$permission->name);
        })->filter()->implode(', ') ?: '-';
    }
}
