<?php

declare(strict_types=1);

namespace Tests\Feature\GraphQL;

use App\Models\Country;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * GraphQL runs under the same access rules as /rest/v1: the middleware
 * stacks of the Data API, the Orion policies and PostgreSQL's Row Level
 * Security. The `directory` table serves `users` behind a policy that
 * allows everything, so only the database policies stand between a member
 * and another account's row (see RestRowLevelSecurityTest).
 */
class GraphQLRowLevelSecurityTest extends GraphQLTestCase
{
    public function test_a_member_reads_only_their_own_row_where_rest_hides_the_others(): void
    {
        $member = $this->actingAsUser('user');
        $other = $this->makeUser('user');

        // What /rest/v1 answers...
        $this->rest('GET', 'directory?select=id&order=id')->assertExactJson([['id' => $member->id]]);
        $this->rest('GET', "directory?select=id&id=eq.{$other->id}")->assertExactJson([]);

        // ...is what GraphQL answers.
        $data = $this->data('query ($other: BigInt!, $email: String!) {
            all: directoryCollection(orderBy: [{id: AscNullsLast}]) { totalCount nodes { id } }
            byFilter: directoryCollection(filter: {id: {eq: $other}}) { totalCount nodes { id email } }
            byEmail: directoryCollection(filter: {email: {eq: $email}}) { nodes { id } }
            byPk: directoryByPk(id: $other) { id email }
        }', ['other' => $other->id, 'email' => $other->email]);

        $this->assertSame(['totalCount' => 1, 'nodes' => [['id' => (string) $member->id]]], $data['all']);
        $this->assertSame(['totalCount' => 0, 'nodes' => []], $data['byFilter']);
        $this->assertSame([], $data['byEmail']['nodes']);
        $this->assertNull($data['byPk']);
    }

    public function test_an_administrator_reads_everybody(): void
    {
        $admin = $this->actingAsUser('admin');
        $member = $this->makeUser('user');

        $data = $this->data('{ directoryCollection(orderBy: [{id: AscNullsLast}]) { nodes { id } } }');

        $this->assertSame([(string) $admin->id, (string) $member->id], array_column($data['directoryCollection']['nodes'], 'id'));
    }

    public function test_a_member_cannot_update_or_delete_another_row(): void
    {
        $member = $this->actingAsUser('user');
        $other = $this->makeUser('user');
        $before = $other->first_name;

        // The target is invisible to the member: nothing matches, nothing changes.
        $data = $this->data('mutation ($other: BigInt!) {
            updateDirectoryCollection(set: {first_name: "Forged"}, filter: {id: {eq: $other}}) { affectedCount records { id } }
            deleteFromDirectoryCollection(filter: {id: {eq: $other}}) { affectedCount records { id } }
        }', ['other' => $other->id]);

        $this->assertSame(['affectedCount' => 0, 'records' => []], $data['updateDirectoryCollection']);
        $this->assertSame(['affectedCount' => 0, 'records' => []], $data['deleteFromDirectoryCollection']);

        // Even a filter matching every row only reaches the member's own.
        $data = $this->data('mutation { updateDirectoryCollection(set: {first_name: "Mine"}, filter: {id: {gt: 0}}, atMost: 100) { affectedCount records { id first_name } } }');
        $this->assertSame(
            ['affectedCount' => 1, 'records' => [['id' => (string) $member->id, 'first_name' => 'Mine']]],
            $data['updateDirectoryCollection'],
        );

        $rows = Rls::asService(fn () => User::query()->orderBy('id')->pluck('first_name', 'id')->all());
        $this->assertSame('Mine', $rows[$member->id]);
        $this->assertSame($before, $rows[$other->id]);
    }

    public function test_a_member_cannot_insert_an_account(): void
    {
        $this->actingAsUser('user');

        // WITH CHECK fails in PostgreSQL: 42501, like on /rest/v1.
        $this->graphql('mutation {
            insertIntoDirectoryCollection(objects: [{first_name: "New", last_name: "Account", email: "new@example.test", slug: "new-account"}]) { affectedCount }
        }')
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.0.extensions.code', '42501');

        $this->assertSame(0, Rls::asService(fn () => User::query()->where('email', 'new@example.test')->count()));
    }

    public function test_relations_are_read_under_the_same_policies(): void
    {
        $country = Country::create(['country_code' => 'CI', 'country_name' => 'Ivory Coast', 'image_url' => 'ci.png', 'dial_code' => '+225']);
        $member = $this->makeUser('user', ['country_id' => $country->id]);
        $other = $this->makeUser('user', ['country_id' => $country->id]);
        Sanctum::actingAs($member, ['*'], 'sanctum');

        // users is admin-only for the Orion policy (UserPolicy::viewAny),
        // like GET /rest/v1/users...
        $this->rest('GET', 'users')->assertStatus(403);
        $this->graphql('{ usersCollection { nodes { id } } }')
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.0.extensions.code', '42501');

        // ...while a row addressed by key is checked with `view`: the member's own row only.
        $data = $this->data('query ($me: BigInt!, $other: BigInt!) {
            me: usersByPk(id: $me) { id country { country_code } }
            other: usersByPk(id: $other) { id }
        }', ['me' => $member->id, 'other' => $other->id]);

        $this->assertSame(['id' => (string) $member->id, 'country' => ['country_code' => 'CI']], $data['me']);
        $this->assertNull($data['other']);
    }

    public function test_an_anonymous_caller_only_reaches_public_tables(): void
    {
        Country::create(['country_code' => 'CI', 'country_name' => 'Ivory Coast', 'image_url' => 'ci.png', 'dial_code' => '+225']);

        $data = $this->data('{ atlasCollection { nodes { country_code } } }');
        $this->assertSame([['country_code' => 'CI']], $data['atlasCollection']['nodes']);

        // Not public: refused like GET /rest/v1/categories (401, PGRST302), the public field is still served.
        $this->graphql('{ atlasCollection { nodes { country_code } } categoriesByPk(id: 1) { id } }')
            ->assertOk()
            ->assertJsonPath('data.atlasCollection.nodes.0.country_code', 'CI')
            ->assertJsonPath('data.categoriesByPk', null)
            ->assertJsonPath('errors.0.extensions.code', 'PGRST302')
            ->assertJsonPath('errors.0.extensions.status', 401);

        // The policy of the public table still refuses anonymous writes.
        $this->graphql('mutation { insertIntoAtlasCollection(objects: [{country_code: "SN", country_name: "Senegal", image_url: "x", dial_code: "+221"}]) { affectedCount } }')
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.0.extensions.code', '42501')
            ->assertJsonPath('errors.0.extensions.status', 401);

        $this->assertSame(0, Country::query()->where('country_code', 'SN')->count());
    }

    public function test_the_gates_of_the_authenticated_stack_apply(): void
    {
        // An unverified e-mail address: refused by `verified` on /rest/v1/categories.
        Sanctum::actingAs($this->makeUser('admin', ['email_verified_at' => null]), ['*'], 'sanctum');
        Country::create(['country_code' => 'CI', 'country_name' => 'Ivory Coast', 'image_url' => 'ci.png', 'dial_code' => '+225']);

        $this->rest('GET', 'categories')->assertStatus(400)->assertJsonPath('code', 'PT400');
        $this->rest('GET', 'atlas?select=country_code')->assertOk();

        $this->graphql('{ atlasCollection { nodes { country_code } } categoriesCollection { nodes { id } } }')
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.0.extensions.code', 'PT400');
        $this->assertSame([['country_code' => 'CI']], $this->data('{ atlasCollection { nodes { country_code } } }')['atlasCollection']['nodes']);

        // A blocked account is refused before GraphQL runs, like on every /rest/v1 route.
        Sanctum::actingAs($this->makeUser('admin', ['is_blocked' => true]), ['*'], 'sanctum');

        $this->graphql('{ atlasCollection { nodes { country_code } } }')
            ->assertStatus(403)
            ->assertJsonPath('errors.0.extensions.code', '42501')
            ->assertJsonMissingPath('data');
    }
}
