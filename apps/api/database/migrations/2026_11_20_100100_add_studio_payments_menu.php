<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Paiements (providers, payment log, refunds, test
 * payment), in the Données group after the external logs (order 22: the group
 * uses 11 to 21). Nothing is done on a database without menus (fresh install:
 * the seeders create them) or where an entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-payments';

    private const ROUTE = '/index/studio/payments';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $auth = DB::table('menus')->where('slug', 'studio-log-drains')->first();

        if ($auth === null) {
            return;
        }

        if (DB::table('menus')->where('slug', self::SLUG)->orWhere('route', self::ROUTE)->exists()) {
            return;
        }

        DB::table('menus')->insert([
            'name' => self::SLUG,
            'slug' => self::SLUG,
            'description' => json_encode([
                'fr' => 'Paiements mobile money : état des fournisseurs, journal des paiements, remboursements et paiement de test.',
                'en' => 'Mobile money payments: provider status, payment log, refunds and test payment.',
                'pt' => 'Pagamentos mobile money: estado dos fornecedores, registo dos pagamentos, reembolsos e pagamento de teste.',
            ]),
            'icon' => 'payments',
            'color' => '#16a34a',
            'route' => self::ROUTE,
            'roles' => $auth->roles,
            'disable' => 1,
            'category_id' => $auth->category_id,
            'order' => 22,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('menus')) {
            return;
        }

        DB::table('menus')->where('slug', self::SLUG)->where('route', self::ROUTE)->delete();
    }
};
