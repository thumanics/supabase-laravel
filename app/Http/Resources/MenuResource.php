<?php

namespace App\Http\Resources;

use App\Services\NotificationService;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Cache;

class MenuResource extends JsonResource
{
    /**
     * Static cache for role display names to avoid N+1 queries within a single request
     */
    private static ?array $roleDisplayNamesCache = null;

    /**
     * Get role display names from cache
     */
    private function getRoleDisplayNames(array $roleNames): array
    {
        if (empty($roleNames)) {
            return [];
        }

        // Load all roles into cache once per request
        if (self::$roleDisplayNamesCache === null) {
            self::$roleDisplayNamesCache = Cache::remember('roles_display_names', 3600, function () {
                return \Spatie\Permission\Models\Role::pluck('display_name', 'name')->toArray();
            });
        }

        // Map role names to display names
        return array_values(array_filter(array_map(
            fn($name) => self::$roleDisplayNamesCache[$name] ?? $name,
            $roleNames
        )));
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        // Get role names from the menu
        $roleNames = $this->roles ?? [];

        // Get display names from cache to avoid N+1 queries
        $roleDisplayNames = $this->getRoleDisplayNames($roleNames);

        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'icon' => $this->icon,
            'color' => $this->color,
            'route' => $this->route,
            'roles' => $roleNames, // Return role names for filtering compatibility
            'roles_display' => implode(', ', $roleDisplayNames), // Display names for UI
            'role_names' => $roleNames, // For backward compatibility (editing)
            'slug' => $this->slug,
            'category_id' => $this->category_id,
            'category' => $this->whenLoaded('category'),
            'disable' => $this->disable,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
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
                $messageContent = $this->successMessage($request);
                NotificationService::sendNewNotification($messageContent);
                activity()->event($request->method())->causedBy($this->clone)->log($messageContent);

                return [
                    'message' => $this->successMessage($request),
                    'data' => $data,
                ];
            }
        }

        return $data;
    }

    private function successMessage($request): string
    {
        switch ($request->method()) {
            case 'POST':
                return __('menus.created');
            case 'PATCH':
                return __('menus.updated');
            case 'PUT':
                return __('menus.updated');
            case 'GET':
                return __('menus.list');
            case 'DELETE':
                return __('menus.deleted');
            default:
                return __('menus.list');
        }
    }
}
