<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PreferenceTableSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        $preferences = [
            [
                'category' => 'preference',
                'field' => 'row_per_page',
                'value' => 25,
            ],
            [
                'category' => 'preference',
                'field' => 'date_format',
                'value' => 1,
            ],
            [
                'category' => 'preference',
                'field' => 'date_sepa',
                'value' => '-',
            ],
            [
                'category' => 'preference',
                'field' => 'date_format_type',
                'value' => 'dd-mm-yyyy',
            ],
        ];

        foreach ($preferences as $preference) {
            // Vérifier si la préférence existe déjà avec la même catégorie et le même champ
            $existingPreference = DB::table('preferences')
                ->where('category', $preference['category'])
                ->where('field', $preference['field'])
                ->first();

            if ($existingPreference) {
                // Keep values changed from the settings screen in production.
                if (app()->environment('production')) {
                    continue;
                }
                // Si elle existe déjà, mettre à jour la valeur
                DB::table('preferences')
                    ->where('category', $preference['category'])
                    ->where('field', $preference['field'])
                    ->update(['value' => $preference['value']]);
            } else {
                // Si elle n'existe pas, insérer la nouvelle préférence
                DB::table('preferences')->insert($preference);
            }
        }
    }
}
