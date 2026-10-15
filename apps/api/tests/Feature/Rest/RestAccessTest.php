<?php

namespace Tests\Feature\Rest;

use App\Models\Country;
use Laravel\Sanctum\Sanctum;

/**
 * Who may reach /rest/v1: same gates as the authenticated /api routes,
 * anonymous access only for tables marked public, policies everywhere.
 */
class RestAccessTest extends RestTestCase
{
    public function test_an_anonymous_caller_is_refused_with_a_postgrest_error(): void
    {
        $this->rest('GET', 'categories')
            ->assertStatus(401)
            ->assertJsonPath('code', 'PGRST302')
            ->assertJsonStructure(['code', 'details', 'hint', 'message']);

        // Unknown tables do not leak their (non-)existence before authentication.
        $this->rest('GET', 'no_such_table')->assertStatus(401);
    }

    public function test_a_session_waiting_for_its_otp_code_is_refused(): void
    {
        $user = $this->makeUser('admin');
        $user->forceFill(['otp_enabled' => true])->save();
        Sanctum::actingAs($user, ['*'], 'sanctum');

        $this->rest('GET', 'categories')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501')
            ->assertJsonPath('details', '{"otp_required":true}');
    }

    public function test_a_blocked_account_is_refused(): void
    {
        $user = $this->makeUser('admin', ['is_blocked' => true]);
        Sanctum::actingAs($user, ['*'], 'sanctum');

        $this->rest('GET', 'categories')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');
    }

    public function test_an_unverified_email_is_refused(): void
    {
        Sanctum::actingAs($this->makeUser('admin', ['email_verified_at' => null]), ['*'], 'sanctum');

        // The app's `verified` middleware answers 400; only the shape changes.
        $this->rest('GET', 'categories')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PT400');
    }

    public function test_a_public_table_is_readable_anonymously_but_not_writable(): void
    {
        Country::create(['country_code' => 'CI', 'country_name' => 'Ivory Coast', 'image_url' => 'ci.png', 'dial_code' => '+225']);

        $this->rest('GET', 'atlas?select=country_code')
            ->assertOk()
            ->assertExactJson([['country_code' => 'CI']]);

        $this->rest('POST', 'atlas', ['country_code' => 'SN', 'country_name' => 'Senegal', 'image_url' => 'x', 'dial_code' => '+221'])
            ->assertStatus(401)
            ->assertJsonPath('code', '42501');
    }

    public function test_the_policy_decides_who_lists_a_table(): void
    {
        $this->actingAsUser('user');

        // Reference data: any authenticated account (OrionPolicyService::viewAny).
        $this->rest('GET', 'categories')->assertOk();

        // The user directory is admin-only (UserPolicy::viewAny).
        $this->rest('GET', 'users')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');
    }

    public function test_a_member_reads_their_own_row_by_key_but_not_another_one(): void
    {
        $member = $this->actingAsUser('user');
        $other = $this->makeUser('user');

        // Orion's show semantics: the row addressed by key, checked with `view`.
        $this->rest('GET', "users?select=id,email&id=eq.{$member->id}", null, ['Accept' => 'application/vnd.pgrst.object+json'])
            ->assertOk()
            ->assertExactJson(['id' => $member->id, 'email' => $member->email]);

        $this->rest('GET', "users?select=id&id=eq.{$other->id}")
            ->assertOk()
            ->assertExactJson([]);

        $this->rest('GET', "users?select=id&id=in.({$member->id},{$other->id})")
            ->assertOk()
            ->assertExactJson([['id' => $member->id]]);
    }

    public function test_the_api_routes_keep_working(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha']);

        $this->getJson('/api/categories')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Alpha');
    }
}
