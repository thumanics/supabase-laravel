<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Country;
use App\Models\Portfolio;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Contract of the asset registry (/api/assets).
 *
 * The enumerations are never hard-coded here either: `type`, `status` and
 * `currency` are checked against config/assets.php, and the inheritance of
 * `capacity_unit` / `currency` is pinned because the Angular list renders the
 * resolved values.
 */
class AssetTest extends TestCase
{
    use RefreshDatabase;

    private Portfolio $portfolio;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);

        $this->portfolio = Portfolio::factory()->currency('XOF')->create(['name' => 'Parc de référence']);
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
            'portfolio_id' => $this->portfolio->id,
            'name' => 'BESS Malicounda',
            'reference' => 'SN-BESS-001',
            'type' => 'battery_storage',
            'status' => 'operational',
            'operator' => 'Senelec',
            'site' => 'Malicounda, région de Thiès',
            'latitude' => 14.4667,
            'longitude' => -16.9333,
            'capacity_value' => 60,
            'commissioned_at' => '2024-11-15',
            'expected_annual_production' => 21900,
            'expected_annual_revenue' => 1850000,
        ], $overrides);
    }

    // ---------------------------------------------------------------- reads --

    public function test_asset_endpoints_require_authentication(): void
    {
        $asset = Asset::factory()->forPortfolio($this->portfolio)->create();

        $this->getJson('/api/assets')->assertStatus(401);
        $this->getJson("/api/assets/{$asset->id}")->assertStatus(401);
    }

    public function test_a_member_can_list_and_read_assets(): void
    {
        $asset = Asset::factory()->forPortfolio($this->portfolio)->create(['name' => 'Ferme solaire Zagtouli']);

        Sanctum::actingAs($this->member());

        $list = $this->getJson('/api/assets?limit=20')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame('Ferme solaire Zagtouli', $list[0]['name']);

        $show = $this->getJson("/api/assets/{$asset->id}")->assertOk()->json('data');
        $this->assertSame($asset->slug, $show['slug']);
    }

    public function test_a_member_cannot_create_update_or_delete_an_asset(): void
    {
        $asset = Asset::factory()->forPortfolio($this->portfolio)->create();

        Sanctum::actingAs($this->member());

        $this->postJson('/api/assets', $this->payload())->assertStatus(403);
        $this->patchJson("/api/assets/{$asset->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->deleteJson("/api/assets/{$asset->id}")->assertStatus(403);

        $this->assertDatabaseCount('assets', 1);
    }

    // --------------------------------------------------------------- writes --

    public function test_an_admin_can_create_an_asset(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $data = $this->postJson('/api/assets', $this->payload())->assertStatus(201)->json('data');

        $this->assertSame('bess-malicounda', $data['slug']);
        $this->assertSame('battery_storage', $data['type']);
        $this->assertSame('operational', $data['status']);
        $this->assertSame('2024-11-15', $data['commissioned_at']);
        $this->assertSame($admin->id, $data['created_by']);

        $this->assertDatabaseHas('assets', [
            'reference' => 'SN-BESS-001',
            'portfolio_id' => $this->portfolio->id,
            'created_by' => $admin->id,
        ]);
    }

    public function test_the_status_defaults_to_planned_when_absent(): void
    {
        Sanctum::actingAs($this->admin());

        $payload = $this->payload();
        unset($payload['status']);

        $data = $this->postJson('/api/assets', $payload)->assertStatus(201)->json('data');

        $this->assertSame('planned', $data['status']);
    }

    public function test_an_asset_can_reference_a_country(): void
    {
        $country = Country::create([
            'country_code' => 'SN',
            'country_name' => 'Senegal',
            'image_url' => '',
            'dial_code' => '+221',
        ]);

        Sanctum::actingAs($this->admin());

        $data = $this->postJson('/api/assets', $this->payload(['country_id' => $country->id]))
            ->assertStatus(201)
            ->json('data');

        $this->assertSame($country->id, $data['country_id']);
    }

    // ----------------------------------------------------------- validation --

    public function test_an_unknown_type_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/assets', $this->payload(['type' => 'fusion']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['type']);

        $this->assertDatabaseCount('assets', 0);
    }

    public function test_an_unknown_status_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/assets', $this->payload(['status' => 'exploded']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }

    public function test_an_unknown_currency_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/assets', $this->payload(['currency' => 'GBP']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['currency']);
    }

    public function test_a_duplicate_slug_or_reference_is_rejected(): void
    {
        Asset::factory()->forPortfolio($this->portfolio)->create([
            'name' => 'Site existant',
            'slug' => 'site-existant',
            'reference' => 'SN-DUP-001',
        ]);

        Sanctum::actingAs($this->admin());

        $this->postJson('/api/assets', $this->payload(['slug' => 'site-existant']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['slug']);

        $this->postJson('/api/assets', $this->payload(['reference' => 'SN-DUP-001']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reference']);
    }

    public function test_an_unknown_portfolio_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/assets', $this->payload(['portfolio_id' => 999999]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['portfolio_id']);
    }

    // ---------------------------------------------------------- inheritance --

    public function test_the_capacity_unit_and_currency_fall_back_in_the_resource(): void
    {
        $inherited = Asset::factory()->forPortfolio($this->portfolio)->create([
            'name' => 'Solaire hérité',
            'type' => 'solar',
            'capacity_unit' => null,
            'currency' => null,
        ]);

        $explicit = Asset::factory()->forPortfolio($this->portfolio)->create([
            'name' => 'Solaire explicite',
            'type' => 'solar',
            'capacity_unit' => 'kWc',
            'currency' => 'EUR',
        ]);

        Sanctum::actingAs($this->member());

        $first = $this->getJson("/api/assets/{$inherited->id}")->assertOk()->json('data');
        $this->assertSame(config('assets.types.solar.capacity_unit'), $first['capacity_unit']);
        $this->assertTrue($first['capacity_unit_inherited']);
        $this->assertSame('XOF', $first['currency']);
        $this->assertTrue($first['currency_inherited']);

        $second = $this->getJson("/api/assets/{$explicit->id}")->assertOk()->json('data');
        $this->assertSame('kWc', $second['capacity_unit']);
        $this->assertFalse($second['capacity_unit_inherited']);
        $this->assertSame('EUR', $second['currency']);
        $this->assertFalse($second['currency_inherited']);
    }

    // -------------------------------------------------------------- filters --

    public function test_assets_can_be_filtered_by_portfolio_and_status(): void
    {
        $other = Portfolio::factory()->create();

        Asset::factory()->forPortfolio($this->portfolio)->create(['name' => 'A', 'status' => 'operational']);
        Asset::factory()->forPortfolio($this->portfolio)->create(['name' => 'B', 'status' => 'operational']);
        Asset::factory()->forPortfolio($this->portfolio)->create(['name' => 'C', 'status' => 'planned']);
        Asset::factory()->forPortfolio($other)->create(['name' => 'D', 'status' => 'operational']);

        Sanctum::actingAs($this->member());

        $byPortfolio = $this->postJson('/api/assets/search?limit=20', [
            'filters' => [
                ['field' => 'portfolio_id', 'operator' => '=', 'value' => $this->portfolio->id],
            ],
        ])->assertOk()->json('data');

        $this->assertCount(3, $byPortfolio);

        $byStatus = $this->postJson('/api/assets/search?limit=20', [
            'filters' => [
                ['field' => 'portfolio_id', 'operator' => '=', 'value' => $this->portfolio->id],
                ['field' => 'status', 'operator' => '=', 'value' => 'operational'],
            ],
        ])->assertOk()->json('data');

        $this->assertCount(2, $byStatus);
        $this->assertEqualsCanonicalizing(['A', 'B'], array_column($byStatus, 'name'));
    }

    public function test_assets_can_be_searched_by_reference(): void
    {
        Asset::factory()->forPortfolio($this->portfolio)->create(['name' => 'Cible', 'reference' => 'SN-FIND-001']);
        Asset::factory()->forPortfolio($this->portfolio)->create(['name' => 'Autre', 'reference' => 'SN-OTHER-002']);

        Sanctum::actingAs($this->member());

        $found = $this->postJson('/api/assets/search?limit=20', [
            'search' => ['value' => 'SN-FIND-001'],
        ])->assertOk()->json('data');

        $this->assertCount(1, $found);
        $this->assertSame('Cible', $found[0]['name']);
    }

    // --------------------------------------------------------------- scopes --

    public function test_the_operational_scope_only_keeps_measuring_statuses(): void
    {
        foreach ((array) config('assets.statuses') as $status) {
            Asset::factory()->forPortfolio($this->portfolio)->create(['status' => $status]);
        }

        $this->assertEqualsCanonicalizing(
            (array) config('assets.measuring_statuses'),
            Asset::query()->operational()->pluck('status')->all()
        );
    }
}
