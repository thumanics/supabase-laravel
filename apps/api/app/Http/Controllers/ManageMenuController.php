<?php

namespace App\Http\Controllers;

use App\Http\Requests\MenuRequest;
use App\Http\Resources\Collections\MenuCollection;
use App\Http\Resources\MenuResource;
use App\Models\Menu;
use App\Models\User;
use App\Notifications\MenuUpdatedNotification;
use App\Policies\MenuPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Notification;
use Orion\Http\Controllers\Controller;
use Orion\Http\Requests\Request;

class ManageMenuController extends Controller
{
    protected $model = Menu::class;

    protected $policy = MenuPolicy::class;

    protected $resource = MenuResource::class;

    protected $collectionResource = MenuCollection::class;

    protected $request = MenuRequest::class;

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
        return ['name', 'route'];
    }

    public function filterableBy(): array
    {
        return ['id', 'name', 'roles', 'category_id'];
    }

    /**
     * Transform filter descriptor before it's applied
     * Handle 'roles' filter specially since it's a JSON field that needs whereJsonContains
     */
    protected function beforeFilterApplied(Request $request, array $filterDescriptor): array
    {
        // Si le filtre est pour 'roles', on utilise l'opérateur 'any in' pour JSON (whereJsonContains)
        if (isset($filterDescriptor['field']) && $filterDescriptor['field'] === 'roles') {
            $filterDescriptor['operator'] = 'any in';
        }

        return $filterDescriptor;
    }

    public function sortableBy(): array
    {
        return ['id', 'name', 'route'];
    }

    /**
     * Relations that may be embedded (`include=` on /api, `select=category(name)` on /rest/v1).
     */
    public function includes(): array
    {
        return ['category'];
    }

    protected function buildIndexFetchQuery(Request $request, array $requestedRelations): Builder
    {
        $query = parent::buildIndexFetchQuery($request, $requestedRelations);

        // Eager load category relationship
        $query->with('category');

        // Appliquer les filtres personnalisés
        $this->applyCustomFilters($query, $request);

        return $query;
    }

    /**
     * Build the search query with eager loading and custom filters
     */
    protected function buildSearchFetchQuery(Request $request, array $requestedRelations): Builder
    {
        $query = parent::buildSearchFetchQuery($request, $requestedRelations);

        // Eager load category relationship for search results too
        $query->with('category');

        return $query;
    }

    /**
     * Apply custom filters from GET parameters only
     * POST filters (for search endpoint) are handled by Orion via beforeFilterApplied
     */
    protected function applyCustomFilters(Builder $query, Request $request): void
    {
        // Filtre par rôle depuis les paramètres GET uniquement (pour les requêtes index)
        // Note: Les filtres POST sont gérés par Orion via beforeFilterApplied
        if ($role = $request->query('role')) {
            $query->whereJsonContains('roles', $role);
        }

        // Filtre par catégorie depuis les paramètres GET uniquement
        if ($categoryId = $request->query('category_id')) {
            $query->where('category_id', $categoryId);
        }
    }

    public function getMenusForCurrentUser(): JsonResponse
    {
        $user = auth()->user();

        if (! $user) {
            return response()->json(['data' => []]);
        }

        $userRoles = $user->roles->pluck('name')->toArray();

        $menus = Menu::query()
            ->with('category') // Eager load category relationship
            ->where(function ($query) use ($userRoles) {
                foreach ($userRoles as $role) {
                    $query->orWhereJsonContains('roles', $role);
                }
            })
            ->orderBy('order')
            ->get();

        return response()->json([
            'data' => MenuResource::collection($menus),
            'meta' => [
                'total' => $menus->count(),
                'user_roles' => $userRoles,
            ],
        ]);
    }

    protected function performStore(Request $request, Model $entity, array $attributes): void
    {
        parent::performStore($request, $entity, $attributes);
        $this->broadcastMenuUpdate('created');
    }

    protected function performUpdate(Request $request, Model $entity, array $attributes): void
    {
        parent::performUpdate($request, $entity, $attributes);
        $this->broadcastMenuUpdate('updated');
    }

    protected function performDestroy(Model $entity): void
    {
        parent::performDestroy($entity);
        $this->broadcastMenuUpdate('deleted');
    }

    private function broadcastMenuUpdate(string $action): void
    {
        $allMenus = Menu::with('category')->orderBy('order')->get();
        $currentUserId = auth()->id() ?? 0;
        $users = User::cursor();

        Notification::send($users, new MenuUpdatedNotification($allMenus, $action, $currentUserId));
    }
}
