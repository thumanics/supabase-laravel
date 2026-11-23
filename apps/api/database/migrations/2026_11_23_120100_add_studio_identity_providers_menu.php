<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Fournisseurs d'identité, in the Accès group
 * after the auth hooks (order 39: the group uses 30 to 38). Nothing is done
 * on a database without menus (fresh install: the seeders create them) or
 * where an entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-identity-providers';

    private const ROUTE = '/index/studio/identity-providers';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $auth = DB::table('menus')->whereIn('slug', ['studio-auth-hooks', 'studio-oauth', 'studio-vault', 'studio-email-templates', 'studio-sms', 'studio-auth'])->orderByDesc('order')->first();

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
                'fr' => 'Fournisseurs d’identité : connexion « Se connecter avec … » par OpenID Connect, et émetteurs de jetons tiers (Firebase, Auth0, Clerk, Cognito…) acceptés par l’API de données et le stockage.',
                'en' => 'Identity providers: “Sign in with …” through OpenID Connect, and third-party token issuers (Firebase, Auth0, Clerk, Cognito…) accepted by the Data API and the storage.',
                'pt' => 'Fornecedores de identidade: início de sessão «Entrar com …» por OpenID Connect, e emissores de tokens de terceiros (Firebase, Auth0, Clerk, Cognito…) aceites pela API de dados e pelo armazenamento.',
            ]),
            'icon' => 'badge',
            'color' => '#4f46e5',
            'route' => self::ROUTE,
            'roles' => $auth->roles,
            'disable' => 1,
            'category_id' => $auth->category_id,
            'order' => 39,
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
