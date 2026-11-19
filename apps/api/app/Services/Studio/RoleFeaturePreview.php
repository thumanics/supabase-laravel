<?php

declare(strict_types=1);

namespace App\Services\Studio;

use App\Http\Resources\MenuResource;
use App\Models\Menu;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;

/**
 * Studio > Modules de la plateforme > "Ce que voit chaque rôle": for one role,
 * which bricks it reaches, the sidebar it gets (the code path of
 * GET /api/user-menus, SidebarMenus) and what is hidden from it and why.
 * Read only.
 *
 * Why a brick or an entry is missing, in this order:
 * - `brick_off`: an administrator turned the brick off;
 * - `admin_only`: the brick is for administrators and the role is not;
 * - `role_not_allowed`: the brick is reachable but its sidebar entries do not
 *   list the role.
 */
class RoleFeaturePreview
{
    public const BRICK_OFF = 'brick_off';

    public const ADMIN_ONLY = 'admin_only';

    public const ROLE_NOT_ALLOWED = 'role_not_allowed';

    public const ADMIN_ROLE = 'admin';

    public function __construct(
        private readonly PlatformFeatures $features,
        private readonly SidebarMenus $sidebar,
    ) {}

    /**
     * The names of the roles, to pick from.
     *
     * @return list<string>
     */
    public function roles(): array
    {
        return array_values(array_unique(Role::query()->orderBy('name')->pluck('name')->all()));
    }

    /**
     * @return array<string, mixed>
     */
    public function for(string $role, Request $request): array
    {
        $allowed = $this->sidebar->allowedFor([$role]);
        $menus = $this->sidebar->forRoles([$role]);
        $shown = $menus->pluck('slug')->all();
        $hiddenSlugs = $this->features->hiddenMenuSlugs();

        $bricks = [];
        $hidden = [];

        foreach (PlatformFeatures::catalogue() as $key => $def) {
            $enabled = $this->features->enabled($key);
            $adminOnly = (bool) $def['admin_only'];
            $reachable = $enabled && (! $adminOnly || $role === self::ADMIN_ROLE);
            $entries = Menu::query()->whereIn('slug', (array) $def['menus'])->pluck('slug')->all();
            $inSidebar = array_intersect($entries, $shown) !== [];

            $reason = match (true) {
                ! $enabled => self::BRICK_OFF,
                $adminOnly && $role !== self::ADMIN_ROLE => self::ADMIN_ONLY,
                $entries !== [] && ! $inSidebar => self::ROLE_NOT_ALLOWED,
                default => null,
            };

            $bricks[] = [
                'key' => $key,
                'icon' => $def['icon'],
                'route' => $def['route'],
                'enabled' => $enabled,
                'admin_only' => $adminOnly,
                'reachable' => $reachable,
                'in_sidebar' => $inSidebar,
                'reason' => $reason,
            ];

            if ($reason !== null) {
                $hidden[] = ['kind' => 'brick', 'key' => $key, 'brick' => $key, 'reason' => $reason];
            }
        }

        foreach ($allowed as $menu) {
            if (in_array($menu->slug, $hiddenSlugs, true)) {
                $hidden[] = ['kind' => 'menu', 'key' => $menu->slug, 'brick' => PlatformFeatures::brickOfMenu($menu->slug), 'reason' => self::BRICK_OFF];
            }
        }

        return [
            'roles' => $this->roles(),
            'role' => $role,
            'bricks' => $bricks,
            'menus' => MenuResource::collection($menus)->resolve($request),
            'groups' => $this->groups($menus),
            'hidden' => $hidden,
        ];
    }

    /**
     * The sidebar by category, in the order of the categories.
     *
     * @param  Collection<int, Menu>  $menus
     * @return list<array{category: array<string, mixed>|null, slugs: list<string>}>
     */
    private function groups($menus): array
    {
        $groups = [];

        foreach ($menus as $menu) {
            $id = (int) $menu->category_id;
            $category = $id === 0 ? null : $menu->category;

            $groups[$id] ??= [
                'order' => $category === null ? PHP_INT_MAX : (int) $category->order,
                'category' => $category === null ? null : [
                    'id' => $category->id,
                    'slug' => $category->slug,
                    'name' => $category->name,
                    'icon' => $category->icon,
                ],
                'slugs' => [],
            ];
            $groups[$id]['slugs'][] = $menu->slug;
        }

        uasort($groups, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_values(array_map(static fn (array $group): array => ['category' => $group['category'], 'slugs' => $group['slugs']], $groups));
    }
}
