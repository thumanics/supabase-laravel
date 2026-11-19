<?php

declare(strict_types=1);

namespace App\Services\Studio;

use App\Models\Menu;
use Illuminate\Support\Collection;

/**
 * What the sidebar gets for a set of roles: the menu entries whose `roles`
 * contain one of them, minus the entries of a platform brick an administrator
 * turned off, or reserved to administrators when the roles hold none. The one code path of GET /api/user-menus and of the role
 * preview of Studio > Modules de la plateforme.
 */
class SidebarMenus
{
    public function __construct(private readonly PlatformFeatures $features) {}

    /**
     * The entries the roles allow, the bricks that are off aside, ordered.
     *
     * @param  list<string>  $roles
     * @return Collection<int, Menu>
     */
    public function forRoles(array $roles): Collection
    {
        $hidden = $this->features->hiddenMenuSlugs(in_array(RoleFeaturePreview::ADMIN_ROLE, $roles, true));
        $menus = $this->allowedFor($roles);

        if ($hidden !== []) {
            $menus = $menus->reject(fn (Menu $menu): bool => in_array($menu->slug, $hidden, true))->values();
        }

        return $menus;
    }

    /**
     * The entries the roles allow, whatever the state of the bricks.
     *
     * @param  list<string>  $roles
     * @return Collection<int, Menu>
     */
    public function allowedFor(array $roles): Collection
    {
        return Menu::query()
            ->with('category')
            ->where(function ($query) use ($roles) {
                foreach ($roles as $role) {
                    $query->orWhereJsonContains('roles', $role);
                }
            })
            ->orderBy('order')
            ->get();
    }
}
