<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Comptabilité (SYSCOHADA entries, chart, journals,
 * rules, periods, exports), in the Données group after Paiements (order 23: the
 * group uses 11 to 22). Nothing is done on a database without menus (fresh
 * install: the seeders create them) or where an entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-accounting';

    private const ROUTE = '/index/studio/accounting';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $auth = DB::table('menus')->whereIn('slug', ['studio-payments', 'studio-log-drains'])->orderByDesc('order')->first();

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
                'fr' => 'Comptabilité SYSCOHADA : écritures, plan comptable, journaux, règles de génération, clôture des périodes et exports (journal, grand livre, balance).',
                'en' => 'SYSCOHADA accounting: entries, chart of accounts, journals, posting rules, period closing and exports (journal, ledger, trial balance).',
                'pt' => 'Contabilidade SYSCOHADA: lançamentos, plano de contas, diários, regras de geração, encerramento de períodos e exportações (diário, razão, balancete).',
            ]),
            'icon' => 'account_balance',
            'color' => '#0f766e',
            'route' => self::ROUTE,
            'roles' => $auth->roles,
            'disable' => 1,
            'category_id' => $auth->category_id,
            'order' => 23,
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
