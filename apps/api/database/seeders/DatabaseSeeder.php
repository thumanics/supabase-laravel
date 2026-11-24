<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database: the reference data every database
     * needs (ReferenceDataSeeder, also what a hosted project receives), then
     * the accounts of the installation (UserSeeder).
     */
    public function run(): void
    {
        if (app()->environment('local')) {
            $this->call([
                ReferenceDataSeeder::class,
                UserSeeder::class,
            ]);

            $this->command->info('DatabaseSeeder a terminé avec succès.');
        }

        if (app()->environment('production')) {
            // Fail BEFORE any seeding when ADMIN_EMAIL / ADMIN_PASSWORD are
            // missing: never a half-seeded production database.
            UserSeeder::assertAdminCredentialsConfigured();

            $this->call([
                ReferenceDataSeeder::class,
                UserSeeder::class,
            ]);

            $this->command->info('DatabaseSeeder a terminé avec succès.');
        }
    }
}
