<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (app()->environment('local')) {
            $this->call([
                TranslationLoaderSeeder::class,
                RoleSeeder::class,
                PermissionSeeder::class,
                CountrySeeder::class,
                CategorySeeder::class,
                UserSeeder::class,
                PermissionRoleTableSeeder::class,
                MenuSeeder::class,

                PreferenceTableSeeder::class,
                MenuDescriptionSeeder::class,
                // After MenuSeeder, which truncates `menus`: AssetsMenuSeeder
                // upserts on top of it and must not be undone by it.
                AssetsMenuSeeder::class,
            ]);

            $this->command->info('DatabaseSeeder a terminé avec succès.');
        }

        if (app()->environment('production')) {
            $this->call([
                TranslationLoaderSeeder::class,
                RoleSeeder::class,
                PermissionSeeder::class,
                CountrySeeder::class,
                CategorySeeder::class,
                UserSeeder::class,
                PermissionRoleTableSeeder::class,
                MenuSeeder::class,

                PreferenceTableSeeder::class,
                MenuDescriptionSeeder::class,
                // After MenuSeeder, which truncates `menus`: AssetsMenuSeeder
                // upserts on top of it and must not be undone by it.
                AssetsMenuSeeder::class,
            ]);

            $this->command->info('DatabaseSeeder a terminé avec succès.');
        }
    }
}
