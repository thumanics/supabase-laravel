<?php

namespace Database\Seeders;

use App\Models\Language;
use Illuminate\Database\Seeder;

/**
 * The languages of the interface. Idempotent: a language is looked up by its
 * code, so the seeder can run again (a new project, a resumed provisioning).
 */
class LanguageSeeder extends Seeder
{
    /** @var list<array{code: string, name: string, flag: string}> */
    public const LANGUAGES = [
        ['code' => 'en', 'name' => 'English', 'flag' => 'https://cdn.jsdelivr.net/npm/country-flag-emoji-json@2.0.0/dist/images/GB.svg'],
        ['code' => 'fr', 'name' => 'Français', 'flag' => 'https://cdn.jsdelivr.net/npm/country-flag-emoji-json@2.0.0/dist/images/FR.svg'],
        ['code' => 'pt', 'name' => 'Portuguese', 'flag' => 'https://cdn.jsdelivr.net/npm/country-flag-emoji-json@2.0.0/dist/images/PT.svg'],
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach (self::LANGUAGES as $language) {
            Language::updateOrCreate(
                ['code' => $language['code']],
                ['name' => $language['name'], 'flag' => $language['flag']],
            );
        }
    }
}
