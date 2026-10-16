<?php

declare(strict_types=1);

namespace App\Services\Modules;

use App\Models\Category;
use App\Models\Menu;
use App\Models\Module;
use App\Observers\MenuObserver;
use Spatie\Permission\Models\Role;

/**
 * Keeps the sidebar (`menus` table) in sync with the module definitions.
 *
 * IMPORTANT — `menus.disable` convention: the column was migrated from boolean
 * to tinyInteger by 2025_08_29_111454_update_menus_disable_to_integer, whose own
 * comment reads "1 = actif, 0 = désactivé", and MenuSeeder stores `disable => true`
 * on every row that is meant to be visible. So `disable = 1` means VISIBLE, not
 * hidden. An enabled module therefore writes `disable = 1`.
 *
 * Notifications: the menu writes go through Eloquent, so
 * App\Observers\MenuObserver broadcasts the sidebar change to the clients.
 * The author gets no "menu created / updated / deleted" acknowledgement on top
 * of the module's own answer (MenuObserver::withoutAuthorAcknowledgement()).
 */
class ModuleMenuSynchronizer
{
    /**
     * Create, update or remove the menu entry that fronts a module.
     */
    public function sync(Module $module): void
    {
        if ($module->trashed() || ! $module->is_enabled) {
            $this->remove($module);

            return;
        }

        $attributes = [
            'name' => $module->slug,
            'route' => $this->routeFor($module),
            'icon' => $module->icon ?: 'widgets',
            'color' => $module->color ?: '#4f46e5',
            'roles' => $this->rolesFor($module),
            'category_id' => $this->categoryIdFor($module),
            'order' => (int) $module->menu_order,
            'disable' => 1, // 1 = visible (see class docblock)
            'description' => $this->descriptionFor($module),
        ];

        MenuObserver::withoutAuthorAcknowledgement(
            fn (): Menu => Menu::updateOrCreate(['slug' => $module->slug], $attributes),
        );
    }

    /**
     * Drop the menu entry (module deleted or disabled). Deleted model by model
     * so App\Observers\MenuObserver tells the clients, like sync() does.
     */
    public function remove(Module $module): void
    {
        MenuObserver::withoutAuthorAcknowledgement(
            fn () => Menu::where('slug', $module->slug)->get()->each->delete(),
        );
    }

    public function routeFor(Module $module): string
    {
        return config('modules.menu_route_prefix', '/index/m/').$module->slug;
    }

    /**
     * An empty `roles` on the module means "every authenticated role", which the
     * sidebar expresses by listing them all.
     *
     * @return array<int, string>
     */
    private function rolesFor(Module $module): array
    {
        $roles = array_values(array_filter((array) ($module->roles ?? [])));

        if ($roles !== []) {
            return $roles;
        }

        $all = Role::query()->pluck('name')->all();

        return $all !== [] ? $all : ['admin'];
    }

    /**
     * `menus.category_id` is NOT NULL (see 2025_08_29_161332_add_category_to_menus_table),
     * so a module without a category falls back to the first one, and a brand
     * new install gets a dedicated "Modules" category rather than a FK error.
     */
    private function categoryIdFor(Module $module): int
    {
        if ($module->category_id !== null && Category::whereKey($module->category_id)->exists()) {
            return (int) $module->category_id;
        }

        $first = Category::query()->orderBy('id')->value('id');

        if ($first !== null) {
            return (int) $first;
        }

        return (int) Category::firstOrCreate(['name' => 'Modules'])->id;
    }

    /**
     * `menus.description` is a json column cast to array by App\Models\Menu.
     *
     * @return array<string, string>
     */
    private function descriptionFor(Module $module): array
    {
        $text = (string) ($module->description ?? $module->label ?? $module->slug);

        return [
            'fr' => $text,
            'en' => $text,
            'pt' => $text,
        ];
    }
}
