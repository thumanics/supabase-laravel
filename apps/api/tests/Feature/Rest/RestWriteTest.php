<?php

namespace Tests\Feature\Rest;

use App\Models\Category;
use App\Models\Country;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;

/**
 * POST / PATCH / DELETE /rest/v1/{table}: every row goes through the Orion
 * controller (Form Request validation, policy, hooks) inside one transaction.
 */
class RestWriteTest extends RestTestCase
{
    private const REPRESENTATION = ['Prefer' => 'return=representation'];

    public function test_insert_one_row_with_representation(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha']);

        $this->rest('POST', 'categories?select=name,slug,order', ['name' => 'Beta'], self::REPRESENTATION)
            ->assertCreated()
            ->assertHeader('Preference-Applied', 'return=representation')
            // `order` comes from CategoryController::performStore (Orion hook).
            ->assertExactJson([['name' => 'Beta', 'slug' => 'beta', 'order' => 2]]);
    }

    public function test_insert_returns_nothing_by_default(): void
    {
        $this->actingAsUser('admin');

        $response = $this->rest('POST', 'categories', ['name' => 'Beta'])->assertCreated();

        $this->assertSame('', $response->getContent());
        $this->assertDatabaseHas('categories', ['name' => 'Beta']);
    }

    public function test_bulk_insert_is_all_or_nothing(): void
    {
        $this->actingAsUser('admin');

        $this->rest('POST', 'categories?select=name', [['name' => 'One'], ['name' => 'Two']], self::REPRESENTATION)
            ->assertCreated()
            ->assertExactJson([['name' => 'One'], ['name' => 'Two']]);

        // The second row fails CategoryRequest (name too long): nothing is kept.
        $this->rest('POST', 'categories', [['name' => 'Three'], ['name' => str_repeat('x', 60)]])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PT422');

        $this->assertDatabaseMissing('categories', ['name' => 'Three']);
    }

    public function test_insert_is_refused_by_the_policy(): void
    {
        $this->actingAsUser('user');

        $this->rest('POST', 'categories', ['name' => 'Beta'])
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');

        $this->assertDatabaseMissing('categories', ['name' => 'Beta']);
    }

    public function test_insert_rejects_an_invalid_body(): void
    {
        $this->actingAsUser('admin');

        $this->rest('POST', 'categories', [])->assertStatus(400)->assertJsonPath('code', 'PGRST102');
        $this->rest('POST', 'categories', [[1, 2]])->assertStatus(400)->assertJsonPath('code', 'PGRST102');
    }

    public function test_database_constraints_map_to_postgres_codes(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha', 'Beta']);

        // `atlas` has no Form Request rules: the NOT NULL constraint answers.
        $this->rest('POST', 'atlas', ['country_code' => 'CI'])
            ->assertStatus(400)
            ->assertJsonPath('code', '23502');

        // categories.name is unique and CategoryRequest::updateRules does not say so.
        $this->rest('PATCH', 'categories?name=in.(Alpha,Beta)', ['name' => 'Same'])
            ->assertStatus(409)
            ->assertJsonPath('code', '23505');
        $this->assertSame(['Alpha', 'Beta'], Category::orderBy('id')->pluck('name')->all());
    }

    public function test_upsert_merges_or_ignores_duplicates(): void
    {
        $this->actingAsUser('admin');
        Country::create(['country_code' => 'CI', 'country_name' => 'Old name', 'image_url' => 'x', 'dial_code' => '+225']);

        $this->rest('POST', 'atlas?on_conflict=country_code&select=country_code,country_name', [
            ['country_code' => 'CI', 'country_name' => 'Ivory Coast'],
            ['country_code' => 'SN', 'country_name' => 'Senegal', 'image_url' => 'x', 'dial_code' => '+221'],
        ], ['Prefer' => 'return=representation,resolution=merge-duplicates'])
            ->assertCreated()
            ->assertExactJson([
                ['country_code' => 'CI', 'country_name' => 'Ivory Coast'],
                ['country_code' => 'SN', 'country_name' => 'Senegal'],
            ]);

        $this->rest('POST', 'atlas?on_conflict=country_code', ['country_code' => 'CI', 'country_name' => 'Ignored'], ['Prefer' => 'resolution=ignore-duplicates'])
            ->assertCreated();

        $this->assertSame('Ivory Coast', Country::where('country_code', 'CI')->value('country_name'));
        $this->assertSame(2, Country::count());
    }

    public function test_update_the_rows_matching_the_filters(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha', 'Beta', 'Gamma']);
        Cache::put('roles_display_names', ['stale'], 3600);

        $this->rest('PATCH', 'categories?select=name,icon&name=eq.Beta', ['name' => 'Renamed', 'icon' => 'star'], self::REPRESENTATION)
            ->assertOk()
            ->assertExactJson([['name' => 'Renamed', 'icon' => 'star']]);

        $this->assertSame(['Alpha', 'Renamed', 'Gamma'], Category::orderBy('id')->pluck('name')->all());

        // RolesController::afterUpdate (Orion hook) clears the roles cache.
        $role = Role::findByName('user', 'api');
        $this->rest('PATCH', "roles?id=eq.{$role->id}", ['name' => 'user', 'display_name' => 'Member'])->assertNoContent();
        $this->assertFalse(Cache::has('roles_display_names'));
    }

    public function test_update_without_filters_is_refused(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha']);

        $this->rest('PATCH', 'categories', ['name' => 'All'])
            ->assertStatus(400)
            ->assertJsonPath('code', '21000');

        $this->assertDatabaseMissing('categories', ['name' => 'All']);
    }

    public function test_update_is_refused_by_the_policy_and_rolled_back(): void
    {
        $this->categories(['Alpha']);
        $this->actingAsUser('user');

        $this->rest('PATCH', 'categories?name=eq.Alpha', ['name' => 'Hacked'])
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');

        $this->assertDatabaseHas('categories', ['name' => 'Alpha']);
    }

    public function test_a_member_updates_their_own_profile_only(): void
    {
        $member = $this->actingAsUser('user');
        $other = $this->makeUser('user', ['first_name' => 'Other']);

        $this->rest('PATCH', "users?select=first_name&id=eq.{$member->id}", ['first_name' => 'Me', 'last_name' => 'Myself', 'email' => $member->email], self::REPRESENTATION)
            ->assertOk()
            ->assertExactJson([['first_name' => 'Me']]);

        // Another account is invisible to them (UserPolicy::view): nothing matches.
        $this->rest('PATCH', "users?id=eq.{$other->id}", ['first_name' => 'Hacked'], self::REPRESENTATION)
            ->assertOk()
            ->assertExactJson([]);
        $this->assertSame('Other', $other->fresh()->first_name);

        // And no self-promotion: UsersController::afterUpdate ignores roles for members.
        $this->rest('PATCH', "users?id=eq.{$member->id}", ['first_name' => 'Me', 'last_name' => 'Myself', 'email' => $member->email, 'roles' => ['admin']])->assertNoContent();
        $this->assertFalse(User::find($member->id)->hasRole('admin'));
    }

    public function test_max_affected_guards_mass_updates(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha', 'Beta']);

        $this->rest('PATCH', 'categories?id=gt.0', ['name' => 'Same'], ['Prefer' => 'max-affected=1'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST124');

        $this->assertDatabaseHas('categories', ['name' => 'Alpha']);
    }

    public function test_single_object_on_write_needs_exactly_one_row(): void
    {
        $this->actingAsUser('admin');
        Country::create(['country_code' => 'CI', 'country_name' => 'Ivory Coast', 'image_url' => 'x', 'dial_code' => '+225']);
        Country::create(['country_code' => 'SN', 'country_name' => 'Senegal', 'image_url' => 'x', 'dial_code' => '+221']);

        $this->rest('PATCH', 'atlas?id=gt.0', ['dial_code' => '+1'], self::REPRESENTATION + ['Accept' => 'application/vnd.pgrst.object+json'])
            ->assertStatus(406)
            ->assertJsonPath('code', 'PGRST116');

        $this->assertSame(0, Country::where('dial_code', '+1')->count(), 'the update is rolled back');

        $this->rest('PATCH', 'atlas?country_code=eq.SN&select=dial_code', ['dial_code' => '+1'], self::REPRESENTATION + ['Accept' => 'application/vnd.pgrst.object+json'])
            ->assertOk()
            ->assertExactJson(['dial_code' => '+1']);
    }

    public function test_delete_the_rows_matching_the_filters(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha', 'Beta', 'Gamma']);

        $this->rest('DELETE', 'categories?select=name&or=(name.eq.Alpha,name.eq.Gamma)', null, self::REPRESENTATION)
            ->assertOk()
            ->assertExactJson([['name' => 'Alpha'], ['name' => 'Gamma']]);

        $this->assertSame(['Beta'], Category::pluck('name')->all());
    }

    public function test_delete_without_filters_is_refused(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha']);

        $this->rest('DELETE', 'categories')
            ->assertStatus(400)
            ->assertJsonPath('code', '21000')
            ->assertJsonPath('message', 'DELETE requires a WHERE clause');

        $this->assertSame(1, Category::count());
    }

    public function test_delete_is_refused_by_the_policy(): void
    {
        $this->categories(['Alpha']);
        $member = $this->actingAsUser('user');

        $this->rest('DELETE', 'categories?name=eq.Alpha')->assertStatus(403);
        $this->assertSame(1, Category::count());

        // UserPolicy::delete: never oneself.
        $this->rest('DELETE', "users?id=eq.{$member->id}")->assertStatus(403);
        $this->assertNotNull($member->fresh());
    }
}
