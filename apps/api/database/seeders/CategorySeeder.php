<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * The groups of the sidebar, in the order they are shown.
 *
 * Idempotent: a group is looked up by name, and the three groups of the
 * former layout are renamed in place (never duplicated), so the menus and
 * the runtime modules attached to them keep their category.
 *
 * Order, icon, position and navigation type are only written when a group
 * is created or renamed by this run: what an administrator changed on an
 * existing group afterwards is kept.
 */
class CategorySeeder extends Seeder
{
    /** Former name => current name. */
    public const RENAMED = [
        'Dashboard' => 'Général',
        'Autorisation' => 'Accès',
        'Administration' => 'Exploitation',
    ];

    /** Current name => icon, in display order. */
    public const GROUPS = [
        'Général' => 'dashboard',
        'Données' => 'table_chart',
        'Accès' => 'security',
        'Automatisation' => 'schedule',
        'Exploitation' => 'settings',
    ];

    public function run(): void
    {
        $renamed = [];

        foreach (self::RENAMED as $former => $current) {
            if (! Category::where('name', $current)->exists()
                && Category::where('name', $former)->update(['name' => $current]) > 0) {
                $renamed[] = $current;
            }
        }

        $previousId = null;
        $order = 0;

        foreach (self::GROUPS as $name => $icon) {
            $order++;
            $category = Category::where('name', $name)->first();

            if ($category === null || in_array($name, $renamed, true)) {
                $category ??= new Category(['name' => $name]);
                $category->fill([
                    'slug' => $this->freeSlug($name, $category->id),
                    'order' => $order,
                    'position_reference_id' => $previousId,
                    'position_type' => $previousId === null ? null : 'after',
                    'icon' => $icon,
                    'navigation_type' => 'subheading',
                ])->save();
            }

            $previousId = $category->id;
        }
    }

    /** The slug of the name, suffixed when a custom group already holds it. */
    private function freeSlug(string $name, ?int $ownId): string
    {
        $base = Str::slug($name);
        $slug = $base;

        for ($suffix = 2; Category::where('slug', $slug)->where('id', '!=', $ownId ?? 0)->exists(); $suffix++) {
            $slug = $base.'-'.$suffix;
        }

        return $slug;
    }
}
