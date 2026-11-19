<?php

namespace App\Http\Controllers;

use App\Http\Requests\MenuRequest;
use App\Http\Resources\Collections\MenuCollection;
use App\Http\Resources\MenuResource;
use App\Models\Menu;
use App\Policies\MenuPolicy;
use App\Services\Studio\PlatformFeatures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Orion\Http\Controllers\Controller;
use Orion\Http\Requests\Request;

/**
 * Menus (/api/menus, /rest/v1/menus). The App\Events\MenuTreeChanged
 * broadcast is sent by App\Observers\MenuObserver, not by this controller's
 * hooks, so every write path notifies.
 */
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

        // The entries of a platform brick that an administrator turned off
        // (Studio > Modules de la plateforme) leave the sidebar.
        $hidden = app(PlatformFeatures::class)->hiddenMenuSlugs();
        if ($hidden !== []) {
            $menus = $menus->reject(fn (Menu $menu): bool => in_array($menu->slug, $hidden, true))->values();
        }

        return response()->json([
            'data' => MenuResource::collection($menus),
            'meta' => [
                'total' => $menus->count(),
                'user_roles' => $userRoles,
            ],
        ]);
    }
}
