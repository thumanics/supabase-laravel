<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\Country;
use App\Models\Portfolio;
use Illuminate\Database\Seeder;

/**
 * A realistic, self-contained demonstration portfolio.
 *
 * Deliberately NOT wired into DatabaseSeeder: an operator runs it explicitly
 * with `php artisan db:seed --class=DemoAssetsSeeder`. It is idempotent — every
 * row is matched on its slug, so running it twice changes nothing.
 */
class DemoAssetsSeeder extends Seeder
{
    public function run(): void
    {
        $portfolio = Portfolio::firstOrCreate(
            ['slug' => 'parc-de-stockage-afrique-de-louest'],
            [
                'name' => "Parc de stockage Afrique de l'Ouest",
                'description' => "Portefeuille d'infrastructures financées en zone UEMOA : stockage par batteries, hébergement de données et production solaire.",
                'manager' => 'SMART Infrastructure Partners',
                'currency' => 'XOF',
                'is_active' => true,
            ]
        );

        foreach ($this->assets() as $definition) {
            $countryCode = $definition['country_code'];
            unset($definition['country_code']);

            Asset::firstOrCreate(
                ['slug' => $definition['slug']],
                $definition + [
                    'portfolio_id' => $portfolio->id,
                    'country_id' => $this->countryId($countryCode),
                ]
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function assets(): array
    {
        return [
            [
                'slug' => 'bess-malicounda',
                'name' => 'BESS Malicounda',
                'reference' => 'SN-BESS-001',
                'type' => 'battery_storage',
                'status' => 'operational',
                'operator' => 'Senelec',
                'country_code' => 'SN',
                'site' => 'Malicounda, région de Thiès',
                'latitude' => 14.4667000,
                'longitude' => -16.9333000,
                'capacity_value' => 60.000,
                'capacity_unit' => 'MWh',
                'commissioned_at' => '2024-11-15',
                'expected_annual_production' => 21900.000,
                'expected_annual_revenue' => 1850000000.00,
                'currency' => 'XOF',
                'notes' => 'Lissage de la pointe du soir sur le réseau interconnecté de la Petite Côte.',
            ],
            [
                'slug' => 'datacenter-de-diamniadio',
                'name' => 'Datacenter de Diamniadio',
                'reference' => 'SN-DC-002',
                'type' => 'datacenter',
                'status' => 'operational',
                'operator' => 'Sénégal Numérique SA',
                'country_code' => 'SN',
                'site' => 'Pôle urbain de Diamniadio, Dakar',
                'latitude' => 14.7286000,
                'longitude' => -17.1839000,
                'capacity_value' => 5.000,
                'capacity_unit' => 'MW',
                'commissioned_at' => '2021-06-22',
                'expected_annual_production' => null,
                'expected_annual_revenue' => 3200000000.00,
                'currency' => 'XOF',
                'notes' => 'Hébergement souverain des données de l\'administration.',
            ],
            [
                'slug' => 'ferme-solaire-de-zagtouli',
                'name' => 'Ferme solaire de Zagtouli',
                'reference' => 'BF-PV-003',
                'type' => 'solar',
                'status' => 'operational',
                'operator' => 'SONABEL',
                'country_code' => 'BF',
                'site' => 'Zagtouli, ouest de Ouagadougou',
                'latitude' => 12.3167000,
                'longitude' => -1.6167000,
                'capacity_value' => 33.000,
                'capacity_unit' => null,
                'commissioned_at' => '2017-11-29',
                'expected_annual_production' => 56000.000,
                'expected_annual_revenue' => 2600000000.00,
                'currency' => null,
                'notes' => "L'unité de capacité et la devise sont laissées vides : elles sont héritées du type (MWc) et du portefeuille (XOF).",
            ],
        ];
    }

    private function countryId(string $code): ?int
    {
        return Country::where('country_code', $code)->value('id');
    }
}
