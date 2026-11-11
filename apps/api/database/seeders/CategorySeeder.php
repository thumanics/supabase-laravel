<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * The groups of the sidebar, in the order they are shown.
 *
 * Idempotent: a group is upserted by name, and the three groups of the
 * former layout are renamed in place (never duplicated), so the menus and
 * the runtime modules attached to them keep their category.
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
        foreach (self::RENAMED as $former => $current) {
            if (! Category::where('name', $current)->exists()) {
                Category::where('name', $former)->update(['name' => $current]);
            }
        }

        $previousId = null;
        $order = 0;

        foreach (self::GROUPS as $name => $icon) {
            $category = Category::updateOrCreate(
                ['name' => $name],
                [
                    'slug' => Str::slug($name),
                    'order' => ++$order,
                    'position_reference_id' => $previousId,
                    'position_type' => $previousId === null ? null : 'after',
                    'icon' => $icon,
                    'navigation_type' => 'subheading',
                ]
            );

            $previousId = $category->id;
        }
    }
}
