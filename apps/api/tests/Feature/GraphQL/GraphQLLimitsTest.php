<?php

declare(strict_types=1);

namespace Tests\Feature\GraphQL;

use RuntimeException;
use SupabaseLaravel\Rest\Operations\Reader;

/**
 * Safety switches of the endpoint: depth and complexity limits,
 * introspection, the feature flag, rate limiting and error details.
 */
class GraphQLLimitsTest extends GraphQLTestCase
{
    private const BOOT = [
        'test_the_query_depth_is_limited' => ['graphql.max_depth' => 4],
        'test_the_query_complexity_is_limited' => ['graphql.max_complexity' => 100],
        'test_introspection_can_be_switched_off' => ['graphql.introspection' => false],
        'test_the_endpoint_can_be_switched_off' => ['graphql.enabled' => false],
        'test_requests_are_rate_limited' => ['graphql.rate_limit' => 2],
    ];

    protected function setUp(): void
    {
        $this->bootConfig = self::BOOT[$this->name()] ?? [];

        parent::setUp();

        $this->actingAsUser('admin');
    }

    public function test_the_query_depth_is_limited(): void
    {
        // Depth 4: categoriesCollection > nodes > menusCollection > nodes > category.
        $this->data('{ categoriesCollection { nodes { menusCollection { nodes { category { name } } } } } }');

        $this->graphql('{ categoriesCollection { nodes { menusCollection { nodes { category { menusCollection { nodes { name } } } } } } } }')
            ->assertOk()
            ->assertJsonMissingPath('data')
            ->assertJsonPath('errors.0.message', 'Max query depth should be 4 but got 6.');
    }

    public function test_the_query_complexity_is_limited(): void
    {
        // 1 + 10 rows x 2 fields = 21.
        $this->data('{ categoriesCollection(first: 10) { nodes { id name } } }');

        // The same selection for 100 rows, and a nested collection, cost too much.
        $this->graphql('{ categoriesCollection(first: 100) { nodes { id name } } }')
            ->assertOk()
            ->assertJsonMissingPath('data')
            ->assertJsonPath('errors.0.message', 'Max query complexity should be 100 but got 301.');

        $response = $this->graphql('{ categoriesCollection(first: 10) { nodes { id menusCollection(first: 10) { nodes { id } } } } }')
            ->assertOk()
            ->assertJsonMissingPath('data');
        $this->assertStringStartsWith('Max query complexity should be 100', $response->json('errors.0.message'));
    }

    public function test_a_batch_of_operations_is_refused(): void
    {
        $operation = ['query' => '{ categoriesCollection { nodes { id } } }'];

        $this->postJson('/graphql/v1', [$operation, $operation])
            ->assertStatus(400)
            ->assertJsonPath('errors.0.message', 'Too many operations in one request.');
    }

    public function test_introspection_is_available_by_default(): void
    {
        $data = $this->data('{ __schema { queryType { name } mutationType { name } } }');

        $this->assertSame(['queryType' => ['name' => 'Query'], 'mutationType' => ['name' => 'Mutation']], $data['__schema']);
    }

    public function test_introspection_can_be_switched_off(): void
    {
        foreach (['{ __schema { types { name } } }', '{ __type(name: "Users") { fields { name } } }'] as $query) {
            $response = $this->graphql($query)->assertOk()->assertJsonMissingPath('data');

            $this->assertStringContainsString('introspection is not allowed', $response->json('errors.0.message'));
        }

        // Ordinary queries are unaffected.
        $this->data('{ categoriesCollection { nodes { id } } }');
    }

    public function test_the_endpoint_can_be_switched_off(): void
    {
        $this->graphql('{ __typename }')->assertNotFound();
        $this->postJson('/graphql', ['query' => '{ __typename }'])->assertNotFound();
    }

    public function test_lighthouse_default_route_is_not_served(): void
    {
        $this->postJson('/graphql', ['query' => '{ __typename }'])->assertNotFound();
        $this->getJson('/graphql/v1?query={__typename}')->assertStatus(405);
    }

    public function test_requests_are_rate_limited(): void
    {
        $this->graphql('{ __typename }')->assertOk();
        $this->graphql('{ __typename }')->assertOk();

        $this->graphql('{ __typename }')
            ->assertStatus(429)
            ->assertJsonPath('errors.0.extensions.code', 'PT429');
    }

    public function test_unexpected_failures_do_not_leak_details(): void
    {
        config(['app.debug' => false]);
        $this->mock(Reader::class)->shouldReceive('select')->andThrow(new RuntimeException('secret detail in /var/www/app'));

        $response = $this->graphql('{ categoriesByPk(id: 1) { id } }')->assertOk();

        $this->assertSame('Internal server error', $response->json('errors.0.message'));
        $this->assertSame('XX000', $response->json('errors.0.extensions.code'));
        $this->assertStringNotContainsString('secret detail', (string) $response->getContent());
        $this->assertStringNotContainsString('trace', (string) $response->getContent());
        $this->assertStringNotContainsString('.php', (string) $response->getContent());
    }

    public function test_a_malformed_request_answers_a_graphql_error(): void
    {
        $this->graphql('{ categoriesCollection { nodes { id }')
            ->assertOk()
            ->assertJsonMissingPath('data')
            ->assertJsonStructure(['errors' => [['message']]]);
    }
}
