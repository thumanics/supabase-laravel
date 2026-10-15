<?php

namespace Database\Seeders;

use App\Models\Country;
use App\Models\Language;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Reset cached roles and permissions
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // Create roles if they don't exist
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);

        $availableLanguages = [
            ['code' => 'en', 'name' => 'English', 'flag' => 'https://cdn.jsdelivr.net/npm/country-flag-emoji-json@2.0.0/dist/images/GB.svg'],
            ['code' => 'fr', 'name' => 'Français', 'flag' => 'https://cdn.jsdelivr.net/npm/country-flag-emoji-json@2.0.0/dist/images/FR.svg'],
            ['code' => 'pt', 'name' => 'Portuguese', 'flag' => 'https://cdn.jsdelivr.net/npm/country-flag-emoji-json@2.0.0/dist/images/PT.svg'],
        ];

        // En production, faker (et donc les factories) n'est pas installé (composer --no-dev).
        // On crée donc uniquement l'admin, de façon idempotente, sans factory.
        if (app()->environment('production')) {
            $this->seedAdminUser($availableLanguages);

            return;
        }

        // Create regular users
        User::factory(150)->create()->each(function ($user) use ($availableLanguages) {
            $user->assignRole('user');
            $user->givePermissionTo(['browse_admin_read']);

            $country = Country::inRandomOrder()->first();
            if ($country) {
                $user->country()->associate($country);
                if ($country->dial_code) {
                    $randomNumber = str_pad((string) rand(100000000, 999999999), 9, '0', STR_PAD_LEFT);
                    $user->phone = $country->dial_code.$randomNumber;
                }
                $user->save();
            }

            // Attach languages to user (assuming many-to-many relationship)
            $languagesToAttach = [];
            foreach ($availableLanguages as $index => $languageData) {
                $language = Language::updateOrCreate(
                    ['code' => $languageData['code']],
                    [
                        'name' => $languageData['name'],
                        'flag' => $languageData['flag'],
                    ]
                );
                $languagesToAttach[$language->id] = ['is_preferred' => ($index === 0)];
            }
            // $user->languages()->sync($languagesToAttach);
        });

        // Create tekie user
        $tekieCountry = Country::where('country_code', 'FR')->first();
        $tekieUser = User::factory()->create([
            'first_name' => 'Tekie',
            'last_name' => 'Developer',
            'photo' => '',
            'email' => 'tekie@tekie.com',
            'phone' => '+33634578291',
            'birthday' => '1990-01-01',
            'password' => Hash::make('P@sser12'),
            'country_id' => $tekieCountry?->id,
            'email_verified_at' => now(),
            'is_blocked' => false,
        ]);
        $tekieUser->assignRole(['user']);
        $tekieUser->givePermissionTo(['browse_admin_create', 'browse_admin_read']);

        // Attach languages to tekie user
        $tekieLanguages = [];
        foreach ($availableLanguages as $index => $languageData) {
            $language = Language::updateOrCreate(
                ['code' => $languageData['code']],
                [
                    'name' => $languageData['name'],
                    'flag' => $languageData['flag'],
                ]
            );
            $tekieLanguages[$language->id] = ['is_preferred' => ($index === 0)];
        }
        // $tekieUser->languages()->sync($tekieLanguages);

        // Create admin user
        $adminCountry = Country::where('country_code', 'US')->first();
        $adminUser = User::factory()->create([
            'first_name' => 'Admin',
            'last_name' => 'Administrator',
            'photo' => '',
            'email' => 'admin@admin.com',
            'phone' => $adminCountry?->dial_code.rand(100000000, 999999999),
            'birthday' => '1985-05-15',
            'password' => Hash::make('P@sser12'),
            'country_id' => $adminCountry?->id,
            'email_verified_at' => now(),
            'is_blocked' => false,
        ]);
        $adminUser->assignRole('admin');
        $adminUser->givePermissionTo(['browse_admin_create', 'browse_admin_read', 'browse_admin_update', 'browse_admin_delete']);

        // Attach languages to admin user
        $adminLanguages = [];
        foreach ($availableLanguages as $index => $languageData) {
            $language = Language::updateOrCreate(
                ['code' => $languageData['code']],
                [
                    'name' => $languageData['name'],
                    'flag' => $languageData['flag'],
                ]
            );
            $adminLanguages[$language->id] = ['is_preferred' => ($index === 0)];
        }
        // $this->setDefaultLanguages($adminUser);

        // Attach languages to admin user
        $adminLanguages = [];
        foreach ($availableLanguages as $index => $languageData) {
            $language = Language::updateOrCreate(
                ['code' => $languageData['code']],
                [
                    'name' => $languageData['name'],
                    'flag' => $languageData['flag'],
                ]
            );
            $adminLanguages[$language->id] = ['is_preferred' => ($index === 0)];
        }
    }

    /**
     * Fails loudly when the production admin identity is not configured.
     * DatabaseSeeder calls it BEFORE any other seeder so a production database
     * is never left half-seeded (translations, roles... but no admin).
     *
     * @throws RuntimeException
     */
    public static function assertAdminCredentialsConfigured(): void
    {
        if ((string) config('services.admin.password') === '') {
            throw new RuntimeException('ADMIN_PASSWORD must be set to seed the production admin user.');
        }

        $adminEmail = (string) config('services.admin.email');
        if ($adminEmail === '' || ! filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('ADMIN_EMAIL must be set to a valid address to seed the production admin user.');
        }
    }

    /**
     * Seed (or refresh) the single production admin user without relying on
     * factories/faker. Idempotent: re-running never creates duplicates.
     *
     * @param  array<int, array{code: string, name: string, flag: string}>  $availableLanguages
     */
    private function seedAdminUser(array $availableLanguages): void
    {
        self::assertAdminCredentialsConfigured();

        $adminPassword = (string) config('services.admin.password');

        foreach ($availableLanguages as $languageData) {
            Language::updateOrCreate(
                ['code' => $languageData['code']],
                ['name' => $languageData['name'], 'flag' => $languageData['flag']],
            );
        }

        $adminCountry = Country::where('country_code', 'US')->first();

        // firstOrCreate (and not updateOrCreate) so a redeploy never resets a
        // password that was changed manually after the initial seed.
        // The password is passed in clear text on purpose: the User model casts
        // 'password' => 'hashed', so the cast hashes it exactly once. Do NOT
        // wrap it in Hash::make() here or behaviour becomes version-dependent.
        $adminUser = User::firstOrCreate(
            ['email' => config('services.admin.email')],
            [
                'first_name' => 'Admin',
                'last_name' => 'Administrator',
                'photo' => '',
                'phone' => $adminCountry?->dial_code.'600000000',
                'birthday' => '1985-05-15',
                'password' => $adminPassword,
                'country_id' => $adminCountry?->id,
                'is_blocked' => false,
            ],
        );

        // email_verified_at is guarded (not in $fillable), so it is silently
        // dropped by firstOrCreate above. The admin login endpoint rejects
        // unverified users (emailVerifyFailed), so we must mark it explicitly.
        if (! $adminUser->hasVerifiedEmail()) {
            $adminUser->markEmailAsVerified();
        }

        $adminUser->assignRole('admin');
        $adminUser->givePermissionTo([
            'browse_admin_create',
            'browse_admin_read',
            'browse_admin_update',
            'browse_admin_delete',
        ]);
    }

    public function setDefaultLanguages($user): void
    {
        $getAppLanguage = app()->getLocale();
        $newLanguageId = DB::table('languages')->where('code', $getAppLanguage)->value('id');
        $user->languages()->attach($newLanguageId, [
            'is_preferred' => true, // Set the new language as preferred
        ]);
    }
}
