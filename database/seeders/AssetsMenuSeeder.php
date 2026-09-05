<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Menu;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Puts the assets domain in the sidenav: portfolios, assets, alerts.
 *
 * Deliberately NOT folded into MenuSeeder, which truncates `menus` on every
 * run: doing that here would delete the menu rows the runtime module manager
 * created at runtime, which are user data, not seed data. This seeder upserts
 * on `slug` instead, so running it twice changes nothing and running it after
 * a module was created keeps that module.
 *
 * Only the three top-level screens get an entry. A portfolio's performance and
 * its reports are reached from the portfolio itself — they need a portfolio to
 * be about, so a global menu entry pointing at them could only lead nowhere.
 */
class AssetsMenuSeeder extends Seeder
{
    private const CATEGORY_SLUG = 'portefeuille';

    public function run(): void
    {
        $category = $this->category();

        $menus = [
            [
                'name' => 'portfolios',
                'slug' => 'portfolios',
                'route' => '/index/portfolios',
                'icon' => 'account_balance',
                'color' => '#0f766e',
                'order' => 20,
                'roles' => ['user', 'admin'],
                'description' => [
                    'fr' => 'Les portefeuilles du fonds et la vue consolidée de chacun.',
                    'en' => 'The fund portfolios and the consolidated view of each one.',
                    'pt' => 'As carteiras do fundo e a visão consolidada de cada uma.',
                ],
            ],
            [
                'name' => 'assets',
                'slug' => 'assets',
                'route' => '/index/assets',
                'icon' => 'flash_on',
                'color' => '#0369a1',
                'order' => 21,
                'roles' => ['user', 'admin'],
                'description' => [
                    'fr' => 'Les actifs financés, leur capacité et les mesures que les exploitants remontent.',
                    'en' => 'The financed assets, their capacity and the measurements operators report.',
                    'pt' => 'Os ativos financiados, a sua capacidade e as medições reportadas pelos operadores.',
                ],
            ],
            [
                'name' => 'alerts',
                'slug' => 'alerts',
                'route' => '/index/alerts',
                'icon' => 'notification_important',
                'color' => '#b91c1c',
                'order' => 22,
                'roles' => ['user', 'admin'],
                'description' => [
                    'fr' => 'Les actifs qui décrochent et ceux qui ne reportent plus, tous portefeuilles confondus.',
                    'en' => 'The assets falling behind and the ones that stopped reporting, across every portfolio.',
                    'pt' => 'Os ativos que ficam aquém e os que deixaram de reportar, em todas as carteiras.',
                ],
            ],
        ];

        foreach ($menus as $menu) {
            Menu::query()->updateOrCreate(
                ['slug' => $menu['slug']],
                [
                    'name' => $menu['name'],
                    'route' => $menu['route'],
                    'icon' => $menu['icon'],
                    'color' => $menu['color'],
                    'order' => $menu['order'],
                    'category_id' => $category->id,
                    // The column reads as its opposite: every working menu in
                    // MenuSeeder carries `disable => true`, and the sidenav
                    // shows them. Follow the convention rather than the name.
                    'disable' => true,
                    // Passed as arrays, NOT json_encode'd: the model casts both
                    // to `array`, so pre-encoding here would store the JSON of a
                    // string and the sidenav's role filter would never match.
                    // MenuSeeder encodes by hand only because it uses
                    // `Menu::insert()`, which bypasses the casts.
                    'roles' => $menu['roles'],
                    'description' => $menu['description'],
                ]
            );
        }
    }

    /**
     * The domain deserves its own group, placed right after the dashboard: it
     * is what the product is for, not an administration detail.
     */
    private function category(): Category
    {
        $dashboard = Category::query()->where('slug', 'dashboard')->first();

        $category = Category::query()->updateOrCreate(
            ['slug' => self::CATEGORY_SLUG],
            [
                'name' => 'Portefeuille',
                'icon' => 'business',
                'navigation_type' => 'subheading',
                'order' => 2,
                'position_reference_id' => $dashboard?->id,
                'position_type' => $dashboard ? 'after' : null,
            ]
        );

        // Make room: the two template groups slide down one rank so the new
        // group lands between the dashboard and the administration section.
        DB::table('categories')
            ->where('slug', 'administration')
            ->update(['order' => 3, 'position_reference_id' => $category->id, 'position_type' => 'after']);

        DB::table('categories')
            ->where('slug', 'autorisation')
            ->update(['order' => 4]);

        return $category;
    }
}
