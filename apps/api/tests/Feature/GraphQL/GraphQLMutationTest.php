<?php

declare(strict_types=1);

namespace Tests\Feature\GraphQL;

use App\Models\Category;

/**
 * Mutations: insert, update and delete through the Data API's Writer
 * (Orion policies, Form Requests and hooks), all or nothing per request.
 */
class GraphQLMutationTest extends GraphQLTestCase
{
    public function test_insert_returns_the_created_rows(): void
    {
        $this->actingAsUser('admin');

        $data = $this->data('mutation ($objects: [CategoriesInsertInput!]!) {
            insertIntoCategoriesCollection(objects: $objects) { affectedCount records { id name slug } }
        }', ['objects' => [['name' => 'One'], ['name' => 'Two']]]);

        $this->assertSame(2, $data['insertIntoCategoriesCollection']['affectedCount']);
        $this->assertSame(['One', 'Two'], array_column($data['insertIntoCategoriesCollection']['records'], 'name'));
        $this->assertSame((string) Category::where('name', 'One')->value('id'), $data['insertIntoCategoriesCollection']['records'][0]['id']);
        $this->assertDatabaseHas('categories', ['name' => 'Two']);
    }

    public function test_insert_is_validated_by_the_form_request_and_is_all_or_nothing(): void
    {
        $this->actingAsUser('admin');

        // The second row fails CategoryRequest (name too long): nothing is kept.
        $this->graphql('mutation ($long: String!) {
            insertIntoCategoriesCollection(objects: [{name: "Three"}, {name: $long}]) { affectedCount }
        }', ['long' => str_repeat('x', 60)])
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.0.extensions.code', 'PT422')
            ->assertJsonPath('errors.0.extensions.status', 422);

        $this->assertDatabaseMissing('categories', ['name' => 'Three']);
    }

    public function test_writes_are_refused_by_the_policy(): void
    {
        $this->categories(['Alpha']);
        $this->actingAsUser('user');

        $this->graphql('mutation { insertIntoCategoriesCollection(objects: [{name: "Beta"}]) { affectedCount } }')
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.0.extensions.code', '42501')
            ->assertJsonPath('errors.0.extensions.status', 403);

        $this->graphql('mutation { updateCategoriesCollection(set: {name: "Hacked"}, filter: {name: {eq: "Alpha"}}) { affectedCount } }')
            ->assertOk()
            ->assertJsonPath('errors.0.extensions.code', '42501');

        $this->graphql('mutation { deleteFromCategoriesCollection(filter: {name: {eq: "Alpha"}}) { affectedCount } }')
            ->assertOk()
            ->assertJsonPath('errors.0.extensions.code', '42501');

        $this->assertSame(['Alpha'], Category::query()->pluck('name')->all());
    }

    public function test_update_changes_the_rows_matching_the_filter(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha', 'Beta']);

        $data = $this->data('mutation {
            updateCategoriesCollection(set: {name: "Renamed", icon: "star"}, filter: {name: {eq: "Alpha"}}) { affectedCount records { name icon } }
        }');

        $this->assertSame(['affectedCount' => 1, 'records' => [['name' => 'Renamed', 'icon' => 'star']]], $data['updateCategoriesCollection']);
        $this->assertEqualsCanonicalizing(['Renamed', 'Beta'], Category::query()->pluck('name')->all());
    }

    public function test_update_and_delete_affect_at_most_one_row_unless_told_otherwise(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha', 'Beta', 'Gamma']);

        $this->graphql('mutation { updateCategoriesCollection(set: {name: "Same"}, filter: {name: {neq: "Gamma"}}) { affectedCount } }')
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.0.extensions.code', 'PGRST124');

        $this->graphql('mutation { deleteFromCategoriesCollection(filter: {name: {neq: "Gamma"}}) { affectedCount } }')
            ->assertOk()
            ->assertJsonPath('errors.0.extensions.code', 'PGRST124');

        $this->assertSame(3, Category::query()->count());

        $data = $this->data('mutation { deleteFromCategoriesCollection(filter: {name: {neq: "Gamma"}}, atMost: 5) { affectedCount records { name } } }');

        $this->assertSame(2, $data['deleteFromCategoriesCollection']['affectedCount']);
        $this->assertEqualsCanonicalizing(['Alpha', 'Beta'], array_column($data['deleteFromCategoriesCollection']['records'], 'name'));
        $this->assertSame(['Gamma'], Category::query()->pluck('name')->all());
    }

    public function test_update_and_delete_need_a_filter(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha', 'Beta']);

        foreach (['{}', '{or: [{}]}', '{not: {}}', '{and: []}'] as $filter) {
            $this->graphql("mutation { deleteFromCategoriesCollection(filter: {$filter}, atMost: 100) { affectedCount } }")
                ->assertOk()
                ->assertJsonPath('data', null)
                ->assertJsonCount(1, 'errors');

            $this->graphql("mutation { updateCategoriesCollection(set: {icon: \"x\"}, filter: {$filter}, atMost: 100) { affectedCount } }")
                ->assertOk()
                ->assertJsonPath('data', null)
                ->assertJsonCount(1, 'errors');
        }

        $this->assertSame(2, Category::query()->whereNull('icon')->count());
    }

    public function test_a_failed_mutation_rolls_the_whole_request_back(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha']);

        // The first field succeeds, the second breaks the unique name rule
        // (execution stops there): nothing is kept and no data is returned.
        $response = $this->graphql('mutation {
            first: insertIntoCategoriesCollection(objects: [{name: "Kept"}]) { affectedCount }
            second: insertIntoCategoriesCollection(objects: [{name: "Alpha"}]) { affectedCount }
            third: insertIntoCategoriesCollection(objects: [{name: "Never"}]) { affectedCount }
        }')->assertOk()->assertJsonPath('data', null);

        $this->assertSame(['PT422'], array_column(array_column($response->json('errors'), 'extensions'), 'code'));
        $this->assertSame(['second'], $response->json('errors.0.path'));
        $this->assertSame(['Alpha'], Category::query()->pluck('name')->all());
    }

    public function test_database_errors_keep_their_postgres_code(): void
    {
        $this->actingAsUser('admin');
        $this->categories(['Alpha']);
        $this->menu('Home', 'Alpha');

        // menus.category_id references the category: the delete violates the foreign key.
        $this->graphql('mutation { deleteFromCategoriesCollection(filter: {name: {eq: "Alpha"}}) { affectedCount } }')
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.0.extensions.code', '23503')
            ->assertJsonPath('errors.0.extensions.status', 409);

        $this->assertDatabaseHas('categories', ['name' => 'Alpha']);
    }
}
