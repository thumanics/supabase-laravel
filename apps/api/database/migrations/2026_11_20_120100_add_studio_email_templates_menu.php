<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Modèles d'e-mails (editable e-mail templates per
 * language), in the Accès group after SMS (order 35: the group uses 30 to 34).
 * Nothing is done on a database without menus (fresh install: the seeders
 * create them) or where an entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-email-templates';

    private const ROUTE = '/index/studio/email-templates';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $auth = DB::table('menus')->whereIn('slug', ['studio-sms', 'studio-auth'])->orderByDesc('order')->first();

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
                'fr' => 'Modifiez les e-mails envoyés par la plateforme (confirmation, lien magique, code, mot de passe, alertes) dans chaque langue, avec aperçu et envoi de test.',
                'en' => 'Edit the e-mails the platform sends (confirmation, magic link, code, password, alerts) in each language, with preview and test send.',
                'pt' => 'Edite os e-mails enviados pela plataforma (confirmação, link mágico, código, palavra-passe, alertas) em cada idioma, com pré-visualização e envio de teste.',
            ]),
            'icon' => 'mail',
            'color' => '#e11d48',
            'route' => self::ROUTE,
            'roles' => $auth->roles,
            'disable' => 1,
            'category_id' => $auth->category_id,
            'order' => 35,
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
