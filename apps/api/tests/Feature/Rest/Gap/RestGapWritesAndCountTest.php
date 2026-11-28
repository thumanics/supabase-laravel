<?php

declare(strict_types=1);

namespace Tests\Feature\Rest\Gap;

use App\Models\Category;

/**
 * `PUT` (single row upsert), `Prefer: return=headers-only` and
 * `Prefer: count=planned|estimated`.
 */
class RestGapWritesAndCountTest extends GapTestCase
{
    private const REPRESENTATION = ['Prefer' => 'return=representation'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsUser('admin');
        $this->categories(['Alpha', 'Beta', 'Gamma', 'Delta']);
    }

    public function test_put_updates_the_row_it_addresses(): void
    {
        $id = (int) Category::where('name', 'Beta')->value('id');

        $this->rest('PUT', "categories?id=eq.{$id}&select=id,name", ['id' => $id, 'name' => 'Renamed'], self::REPRESENTATION)
            ->assertOk()
            ->assertExactJson([['id' => $id, 'name' => 'Renamed']]);

        $this->rest('PUT', "categories?id=eq.{$id}", ['id' => $id, 'name' => 'Again'])->assertNoContent();
        $this->assertDatabaseHas('categories', ['id' => $id, 'name' => 'Again']);
        $this->assertSame(4, Category::count());
    }

    public function test_put_inserts_the_row_with_the_key_of_the_url(): void
    {
        $id = (int) Category::max('id') + 1000;

        $this->rest('PUT', "categories?id=eq.{$id}&select=id,name", ['id' => $id, 'name' => 'Fresh'], self::REPRESENTATION)
            ->assertOk()
            ->assertExactJson([['id' => $id, 'name' => 'Fresh']]);

        $this->assertDatabaseHas('categories', ['id' => $id, 'name' => 'Fresh']);
    }

    public function test_put_is_strict_about_the_key(): void
    {
        $id = (int) Category::where('name', 'Beta')->value('id');

        $this->rest('PUT', "categories?id=eq.{$id}", ['id' => $id + 1, 'name' => 'X'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST115');
        $this->rest('PUT', "categories?id=eq.{$id}", ['name' => 'X'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST115');

        foreach (['categories?name=eq.Beta', 'categories', "categories?id=gt.{$id}", "categories?id=eq.{$id}&name=eq.Beta", "categories?id=not.eq.{$id}"] as $path) {
            $this->rest('PUT', $path, ['id' => $id, 'name' => 'X'])
                ->assertStatus(405)
                ->assertJsonPath('code', 'PGRST105');
        }

        $this->rest('PUT', "categories?id=eq.{$id}&limit=1", ['id' => $id, 'name' => 'X'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST114');

        $this->rest('PUT', "categories?id=eq.{$id}", [['id' => $id, 'name' => 'X']])
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST102');

        $this->assertDatabaseHas('categories', ['id' => $id, 'name' => 'Beta']);
    }

    public function test_put_goes_through_the_policy(): void
    {
        $id = (int) Category::where('name', 'Beta')->value('id');
        $this->actingAsUser('user');

        $this->rest('PUT', "categories?id=eq.{$id}", ['id' => $id, 'name' => 'X'])->assertStatus(403);
        $this->rest('PUT', 'categories?id=eq.99999', ['id' => 99999, 'name' => 'X'])->assertStatus(403);
        $this->assertDatabaseHas('categories', ['id' => $id, 'name' => 'Beta']);
    }

    public function test_put_never_overwrites_a_row_the_caller_cannot_see(): void
    {
        $owner = $this->makeUser('user');
        $ann = $this->writeAuthor('Ann');
        $draft = $this->writePost($ann, 'Draft', ['published' => false, 'user_id' => $owner->id]);
        $intruder = $this->actingAsUser('user');

        // Hidden by Row Level Security: the PUT becomes an insert, which the key refuses.
        $this->rest('PUT', self::POSTS."?id=eq.{$draft}", ['id' => $draft, 'author_id' => $ann->id, 'user_id' => $intruder->id, 'title' => 'Taken'])
            ->assertStatus(409)
            ->assertJsonPath('code', '23505');

        // And a row the policy would not let the caller own is refused by its WITH CHECK.
        $this->rest('PUT', self::POSTS."?id=eq.{$draft}", ['id' => $draft, 'author_id' => $ann->id, 'user_id' => $owner->id, 'title' => 'Taken'])
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');

        $this->assertDatabaseHas(self::POSTS, ['id' => $draft, 'title' => 'Draft', 'user_id' => $owner->id]);
    }

    public function test_headers_only_gives_the_location_of_the_inserted_row(): void
    {
        $response = $this->rest('POST', 'categories', ['name' => 'Omega'], ['Prefer' => 'return=headers-only'])
            ->assertCreated()
            ->assertHeader('Preference-Applied', 'return=headers-only');

        $this->assertSame('', $response->getContent());
        $this->assertSame('/rest/v1/categories?id=eq.'.Category::where('name', 'Omega')->value('id'), $response->headers->get('Location'));

        $id = (int) Category::where('name', 'Beta')->value('id');
        $response = $this->rest('PATCH', "categories?id=eq.{$id}", ['name' => 'Beta2'], ['Prefer' => 'return=headers-only'])->assertNoContent();
        $this->assertFalse($response->headers->has('Location'));
    }

    public function test_planned_count_is_the_planner_estimate(): void
    {
        $response = $this->rest('GET', 'categories?select=id&name=neq.Nope', null, ['Prefer' => 'count=planned'])
            ->assertHeader('Preference-Applied', 'count=planned');

        $this->assertContains($response->getStatusCode(), [200, 206]);
        $this->assertMatchesRegularExpression('#^0-3/\d+$#', (string) $response->headers->get('Content-Range'));
        $this->assertCount(4, $response->json());

        // An offset past an estimate is not an error: only an exact total is trusted.
        $this->rest('GET', 'categories?select=id&offset=50', null, ['Prefer' => 'count=planned'])
            ->assertSuccessful()
            ->assertExactJson([]);
    }

    public function test_estimated_count_is_exact_below_max_rows_and_an_estimate_beyond(): void
    {
        $this->rest('GET', 'categories?select=id', null, ['Prefer' => 'count=estimated'])
            ->assertOk()
            ->assertHeader('Content-Range', '0-3/4');

        $this->rest('GET', 'categories?select=id&name=in.(Alpha,Beta)', null, ['Prefer' => 'count=estimated'])
            ->assertOk()
            ->assertHeader('Content-Range', '0-1/2');

        config(['rest.max_rows' => 2]);

        $response = $this->rest('GET', 'categories?select=id', null, ['Prefer' => 'count=estimated'])->assertStatus(206);
        $this->assertMatchesRegularExpression('#^0-1/(\d+)$#', (string) $response->headers->get('Content-Range'));
        $this->assertGreaterThanOrEqual(3, (int) explode('/', (string) $response->headers->get('Content-Range'))[1]);
    }

    public function test_estimates_never_count_what_row_level_security_hides(): void
    {
        $ann = $this->writeAuthor('Ann');
        $this->writePost($ann, 'Public');
        $this->writePost($ann, 'Hidden', ['published' => false]);
        $this->actingAsUser('user');

        $this->rest('GET', self::POSTS.'?select=title', null, ['Prefer' => 'count=estimated'])
            ->assertOk()
            ->assertHeader('Content-Range', '0-0/1')
            ->assertExactJson([['title' => 'Public']]);
    }
}
