<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Portfolio;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Contract of the portfolio registry (/api/portfolios).
 *
 * Reads are open to every authenticated account, writes to administrators. The
 * aggregate view (/api/portfolios/{slug}/overview) is pinned here too, because
 * the Angular dashboard reads its exact shape.
 */
class PortfolioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
    }

    /** The factory randomises `is_blocked`; pin every account to a usable state. */
    private function activeUser(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'otp_enabled' => false,
            'is_blocked' => false,
        ]);
    }

    private function member(): User
    {
        $user = $this->activeUser();
        $user->assignRole('user');

        return $user;
    }

    private function admin(): User
    {
        $user = $this->activeUser();
        $user->assignRole('admin');

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Parc de stockage Afrique de l\'Ouest',
            'description' => 'Portefeuille de démonstration',
            'manager' => 'SMART Infrastructure Partners',
            'currency' => 'XOF',
            'is_active' => true,
        ], $overrides);
    }

    // ---------------------------------------------------------------- reads --

    public function test_portfolio_endpoints_require_authentication(): void
    {
        $portfolio = Portfolio::factory()->create();

        $this->getJson('/api/portfolios')->assertStatus(401);
        $this->getJson("/api/portfolios/{$portfolio->id}")->assertStatus(401);
        $this->getJson("/api/portfolios/{$portfolio->slug}/overview")->assertStatus(401);
    }

    public function test_a_member_can_list_and_read_portfolios(): void
    {
        $portfolio = Portfolio::factory()->create(['name' => 'Parc solaire Sahel']);
        Asset::factory()->count(2)->forPortfolio($portfolio)->create();

        Sanctum::actingAs($this->member());

        $list = $this->getJson('/api/portfolios?limit=20')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame('Parc solaire Sahel', $list[0]['name']);
        $this->assertSame(2, $list[0]['assets_count']);

        $show = $this->getJson("/api/portfolios/{$portfolio->id}")->assertOk()->json('data');
        $this->assertSame($portfolio->slug, $show['slug']);
    }

    public function test_a_member_cannot_create_update_or_delete_a_portfolio(): void
    {
        $portfolio = Portfolio::factory()->create();

        Sanctum::actingAs($this->member());

        $this->postJson('/api/portfolios', $this->payload())->assertStatus(403);
        $this->patchJson("/api/portfolios/{$portfolio->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->deleteJson("/api/portfolios/{$portfolio->id}")->assertStatus(403);

        $this->assertDatabaseCount('portfolios', 1);
    }

    // --------------------------------------------------------------- writes --

    public function test_an_admin_can_create_a_portfolio_and_the_creator_is_stamped(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $data = $this->postJson('/api/portfolios', $this->payload())
            ->assertStatus(201)
            ->json('data');

        $this->assertSame('parc-de-stockage-afrique-de-louest', $data['slug']);
        $this->assertSame('XOF', $data['currency']);
        $this->assertTrue($data['is_active']);
        $this->assertSame($admin->id, $data['created_by']);
    }

    public function test_created_by_cannot_be_forged_through_the_payload(): void
    {
        $admin = $this->admin();
        $someoneElse = $this->member();

        Sanctum::actingAs($admin);

        $data = $this->postJson('/api/portfolios', $this->payload(['created_by' => $someoneElse->id]))
            ->assertStatus(201)
            ->json('data');

        $this->assertSame($admin->id, $data['created_by']);
    }

    public function test_the_currency_defaults_to_xof_when_absent(): void
    {
        Sanctum::actingAs($this->admin());

        $payload = $this->payload();
        unset($payload['currency']);

        $data = $this->postJson('/api/portfolios', $payload)->assertStatus(201)->json('data');

        $this->assertSame('XOF', $data['currency']);
    }

    public function test_an_unknown_currency_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/portfolios', $this->payload(['currency' => 'GBP']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['currency']);

        $this->assertDatabaseCount('portfolios', 0);
    }

    public function test_a_duplicate_slug_is_rejected(): void
    {
        Portfolio::factory()->create(['name' => 'Parc historique', 'slug' => 'parc-historique']);

        Sanctum::actingAs($this->admin());

        $this->postJson('/api/portfolios', $this->payload(['slug' => 'parc-historique']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['slug']);
    }

    public function test_an_admin_can_update_and_soft_delete_a_portfolio(): void
    {
        $portfolio = Portfolio::factory()->create();

        Sanctum::actingAs($this->admin());

        $this->patchJson("/api/portfolios/{$portfolio->id}", ['name' => 'Nouveau nom', 'currency' => 'EUR'])
            ->assertSuccessful();

        $this->assertDatabaseHas('portfolios', ['id' => $portfolio->id, 'name' => 'Nouveau nom', 'currency' => 'EUR']);

        $this->deleteJson("/api/portfolios/{$portfolio->id}")->assertSuccessful();
        $this->assertSoftDeleted('portfolios', ['id' => $portfolio->id]);
    }

    public function test_deleting_a_portfolio_cascades_to_its_assets(): void
    {
        $portfolio = Portfolio::factory()->create();
        $asset = Asset::factory()->forPortfolio($portfolio)->create();

        Sanctum::actingAs($this->admin());

        $this->deleteJson("/api/portfolios/{$portfolio->id}")->assertSuccessful();

        $this->assertSoftDeleted('portfolios', ['id' => $portfolio->id]);
        $this->assertSoftDeleted('assets', ['id' => $asset->id]);

        $this->deleteJson("/api/portfolios/{$portfolio->id}?force=true")->assertSuccessful();

        $this->assertDatabaseMissing('portfolios', ['id' => $portfolio->id]);
        $this->assertDatabaseMissing('assets', ['id' => $asset->id]);
    }

    // ------------------------------------------------------------- overview --

    public function test_the_overview_returns_the_aggregates_of_the_portfolio(): void
    {
        $portfolio = Portfolio::factory()->currency('XOF')->create(['name' => 'Parc mixte UEMOA']);
        $other = Portfolio::factory()->create();

        $this->seedOverviewAssets($portfolio);

        // Noise that must never leak into the aggregates.
        Asset::factory()->forPortfolio($other)->create([
            'name' => 'Hors portefeuille',
            'type' => 'wind',
            'status' => 'operational',
            'capacity_value' => 999,
            'expected_annual_production' => 999,
            'expected_annual_revenue' => 999,
        ]);

        Sanctum::actingAs($this->member());

        $data = $this->getJson("/api/portfolios/{$portfolio->slug}/overview")->assertOk()->json('data');

        $this->assertSame($portfolio->id, $data['portfolio']['id']);
        $this->assertSame('Parc mixte UEMOA', $data['portfolio']['name']);
        $this->assertSame(4, $data['assets_total']);
        $this->assertSame(['maintenance' => 1, 'operational' => 2, 'planned' => 1], $this->sorted($data['assets_by_status']));
        $this->assertSame(
            ['battery_storage' => 2, 'datacenter' => 1, 'solar' => 1],
            $this->sorted($data['assets_by_type'])
        );

        $this->assertEqualsWithDelta(100.0, $data['capacity_by_unit']['MWh'], 0.001);
        $this->assertEqualsWithDelta(5.0, $data['capacity_by_unit']['MW'], 0.001);
        $this->assertEqualsWithDelta(33.0, $data['capacity_by_unit']['MWc'], 0.001);

        $this->assertEqualsWithDelta(31900.0, $data['expected_annual_production'], 0.001);
        $this->assertEqualsWithDelta(1750000.0, $data['expected_annual_revenue'], 0.01);
        $this->assertSame('XOF', $data['currency']);
    }

    public function test_the_overview_of_an_empty_portfolio_is_all_zeros(): void
    {
        $portfolio = Portfolio::factory()->create();

        Sanctum::actingAs($this->member());

        $data = $this->getJson("/api/portfolios/{$portfolio->slug}/overview")->assertOk()->json('data');

        $this->assertSame(0, $data['assets_total']);
        $this->assertSame([], $data['assets_by_status']);
        $this->assertSame([], $data['assets_by_type']);
        $this->assertSame([], $data['capacity_by_unit']);
        $this->assertEqualsWithDelta(0.0, $data['expected_annual_production'], 0.001);
        $this->assertEqualsWithDelta(0.0, $data['expected_annual_revenue'], 0.001);
    }

    public function test_the_overview_ignores_deleted_assets(): void
    {
        $portfolio = Portfolio::factory()->create();
        Asset::factory()->forPortfolio($portfolio)->create(['capacity_value' => 10, 'type' => 'wind']);
        $dropped = Asset::factory()->forPortfolio($portfolio)->create(['capacity_value' => 90, 'type' => 'wind']);
        $dropped->delete();

        Sanctum::actingAs($this->member());

        $data = $this->getJson("/api/portfolios/{$portfolio->slug}/overview")->assertOk()->json('data');

        $this->assertSame(1, $data['assets_total']);
        $this->assertEqualsWithDelta(10.0, $data['capacity_by_unit']['MW'], 0.001);
    }

    /**
     * Four assets whose aggregates are known by hand:
     * 100 MWh + 5 MW + 33 MWc, 31 900 of production, 1 750 000 of revenue.
     */
    private function seedOverviewAssets(Portfolio $portfolio): void
    {
        Asset::factory()->forPortfolio($portfolio)->create([
            'name' => 'BESS Malicounda',
            'reference' => 'SN-BESS-001',
            'type' => 'battery_storage',
            'status' => 'operational',
            'capacity_value' => 60,
            'capacity_unit' => null,
            'expected_annual_production' => 21900,
            'expected_annual_revenue' => 1000000,
        ]);

        Asset::factory()->forPortfolio($portfolio)->create([
            'name' => 'BESS Kaolack',
            'reference' => 'SN-BESS-002',
            'type' => 'battery_storage',
            'status' => 'operational',
            'capacity_value' => 40,
            'capacity_unit' => 'MWh',
            'expected_annual_production' => 10000,
            'expected_annual_revenue' => 500000,
        ]);

        Asset::factory()->forPortfolio($portfolio)->create([
            'name' => 'Datacenter Diamniadio',
            'reference' => 'SN-DC-003',
            'type' => 'datacenter',
            'status' => 'maintenance',
            'capacity_value' => 5,
            'capacity_unit' => null,
            'expected_annual_production' => null,
            'expected_annual_revenue' => 250000,
        ]);

        Asset::factory()->forPortfolio($portfolio)->create([
            'name' => 'Ferme solaire Zagtouli',
            'reference' => 'BF-PV-004',
            'type' => 'solar',
            'status' => 'planned',
            'capacity_value' => 33,
            'capacity_unit' => null,
            'expected_annual_production' => null,
            'expected_annual_revenue' => null,
        ]);
    }

    /**
     * @param  array<string, int>  $counts
     * @return array<string, int>
     */
    private function sorted(array $counts): array
    {
        ksort($counts);

        return $counts;
    }
}
