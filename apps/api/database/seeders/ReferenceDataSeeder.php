<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * What a database needs before anybody signs in, and that is not an account:
 * translations, roles, permissions (and which role holds which), countries,
 * languages, the groups and the entries of the sidebar, the default
 * preferences. No user, no demonstration data, nothing read from
 * ADMIN_EMAIL / ADMIN_PASSWORD.
 *
 * Runs in every environment and can run again: every seeder listed here
 * looks its rows up before writing them. The installation gets it from
 * DatabaseSeeder (followed by its accounts), a hosted project from the `seed`
 * step of its provisioning (App\Platform\Provisioning\ArtisanProjectSeeder).
 */
class ReferenceDataSeeder extends Seeder
{
    /**
     * In order: the sidebar entries need their groups, the role permissions
     * need the roles and the permissions.
     *
     * @var list<class-string<Seeder>>
     */
    public const SEEDERS = [
        TranslationLoaderSeeder::class,
        RoleSeeder::class,
        PermissionSeeder::class,
        CountrySeeder::class,
        LanguageSeeder::class,
        CategorySeeder::class,
        PermissionRoleTableSeeder::class,
        MenuSeeder::class,
        PreferenceTableSeeder::class,
        MenuDescriptionSeeder::class,
    ];

    public function run(): void
    {
        $this->call(self::SEEDERS);
    }
}
