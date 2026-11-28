<?php

declare(strict_types=1);

namespace Tests\Feature\Rest\Gap;

use Laravel\Sanctum\Sanctum;

/**
 * Embedded resources as supabase-js asks for them: `!inner`, a relation
 * hint (`table!relation`), and filters, order and limit on the embed.
 */
class RestGapEmbeddingTest extends GapTestCase
{
    private GapAuthor $ann;

    private GapAuthor $cy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ann = $this->writeAuthor('Ann');
        $this->writeAuthor('Bob');
        $this->cy = $this->writeAuthor('Cy');

        $this->writePost($this->ann, 'A1', ['tags' => '{x}']);
        $this->writePost($this->ann, 'A2', ['tags' => '{y}']);
        $this->writePost($this->ann, 'A3', ['tags' => '{y}']);
        $this->writePost($this->cy, 'C1', ['tags' => '{y}', 'reviewer_id' => $this->ann->id]);
        $this->writePost($this->cy, 'C2', ['tags' => '{z}']);
    }

    public function test_inner_keeps_the_parents_that_have_children(): void
    {
        $response = $this->rest('GET', self::AUTHORS.'?select=*,posts!inner(*)&order=name')->assertOk();

        $this->assertSame(['Ann', 'Cy'], $this->column($response, 'name'));
        $this->assertCount(3, $response->json('0.posts'));

        // Without it every author comes back, with an empty list.
        $response = $this->rest('GET', self::AUTHORS.'?select=name,posts(title)&order=name')->assertOk();
        $this->assertSame(['Ann', 'Bob', 'Cy'], $this->column($response, 'name'));
        $this->assertSame([], $response->json('1.posts'));
    }

    public function test_inner_counts_and_obeys_row_level_security(): void
    {
        $owner = $this->makeUser('user');
        $dan = $this->writeAuthor('Dan');
        $this->writePost($dan, 'Hidden', ['published' => false, 'user_id' => $owner->id]);

        $this->rest('GET', self::AUTHORS.'?select=name,posts!inner(title)&order=name', null, ['Prefer' => 'count=exact'])
            ->assertOk()
            ->assertHeader('Content-Range', '0-1/2')
            ->assertJsonPath('1.name', 'Cy');

        Sanctum::actingAs($owner, ['*'], 'sanctum');
        $response = $this->rest('GET', self::AUTHORS.'?select=name,posts!inner(title)&order=name')->assertOk();
        $this->assertSame(['Ann', 'Cy', 'Dan'], $this->column($response, 'name'));
    }

    public function test_a_filter_on_an_inner_embed_filters_the_parents_too(): void
    {
        $this->rest('GET', self::AUTHORS.'?select=name,posts!inner(title)&posts.title=eq.C1')
            ->assertOk()
            ->assertExactJson([['name' => 'Cy', 'posts' => [['title' => 'C1']]]]);

        $this->rest('GET', self::AUTHORS.'?select=name,posts!inner(title)&posts.tags=cs.{x}')
            ->assertOk()
            ->assertExactJson([['name' => 'Ann', 'posts' => [['title' => 'A1']]]]);

        $this->rest('GET', self::AUTHORS.'?select=name,posts!inner(title)&posts.or=(title.eq.A2,tags.cs.{z})&order=name&posts.order=title')
            ->assertOk()
            ->assertExactJson([
                ['name' => 'Ann', 'posts' => [['title' => 'A2']]],
                ['name' => 'Cy', 'posts' => [['title' => 'C2']]],
            ]);
    }

    public function test_a_filter_on_a_plain_embed_only_filters_its_rows(): void
    {
        $this->rest('GET', self::AUTHORS.'?select=name,posts(title)&posts.title=eq.C1&order=name')
            ->assertOk()
            ->assertExactJson([
                ['name' => 'Ann', 'posts' => []],
                ['name' => 'Bob', 'posts' => []],
                ['name' => 'Cy', 'posts' => [['title' => 'C1']]],
            ]);
    }

    public function test_order_and_limit_apply_to_each_parent(): void
    {
        $this->rest('GET', self::AUTHORS.'?select=name,posts(title)&posts.order=title.desc&posts.limit=2&order=name')
            ->assertOk()
            ->assertExactJson([
                ['name' => 'Ann', 'posts' => [['title' => 'A3'], ['title' => 'A2']]],
                ['name' => 'Bob', 'posts' => []],
                ['name' => 'Cy', 'posts' => [['title' => 'C2'], ['title' => 'C1']]],
            ]);

        // The embed may be named by its alias.
        $this->rest('GET', self::AUTHORS.'?select=name,written:posts(title)&written.order=title.desc.nullslast&written.limit=1&name=eq.Ann')
            ->assertOk()
            ->assertExactJson([['name' => 'Ann', 'written' => [['title' => 'A3']]]]);
    }

    public function test_a_hint_chooses_the_relation(): void
    {
        $this->rest('GET', self::AUTHORS.'?select=name,gap_posts!reviews(title)&name=eq.Ann')
            ->assertOk()
            ->assertExactJson([['name' => 'Ann', 'gap_posts' => [['title' => 'C1']]]]);

        $this->rest('GET', self::AUTHORS.'?select=name,reviewed:gap_posts!reviews!inner(title)')
            ->assertOk()
            ->assertExactJson([['name' => 'Ann', 'reviewed' => [['title' => 'C1']]]]);

        $this->rest('GET', self::POSTS.'?select=title,gap_authors!reviewer(name),author(name)&title=eq.C1')
            ->assertOk()
            ->assertExactJson([['title' => 'C1', 'gap_authors' => ['name' => 'Ann'], 'author' => ['name' => 'Cy']]]);
    }

    public function test_a_hint_that_leads_elsewhere_is_refused(): void
    {
        $this->rest('GET', self::POSTS.'?select=title,users!reviewer(name)')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST200');

        $this->rest('GET', self::AUTHORS.'?select=name,gap_posts!nope(title)')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST200');

        $this->rest('GET', self::AUTHORS.'?select=name!inner')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST100');
    }

    public function test_embedded_columns_follow_the_whitelists(): void
    {
        $this->rest('GET', self::AUTHORS.'?posts.title=eq.C1')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST108');

        $this->rest('GET', self::AUTHORS.'?select=name,posts(title)&posts.body=eq.x')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501')
            ->assertJsonPath('hint', "Add 'posts.body' to filterableBy() of SupabaseLaravel\\Rest\\Orion\\ConfiguredResourceController.");

        $this->rest('GET', self::AUTHORS.'?select=name,posts(title)&posts.order=body')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');

        $this->rest('GET', self::AUTHORS.'?select=name,posts(title)&posts.nope=eq.x')
            ->assertStatus(400)
            ->assertJsonPath('code', '42703');

        // The key of the embedded table is always accepted.
        $this->rest('GET', self::AUTHORS.'?select=name,posts!inner(title)&posts.id=gt.0&name=eq.Bob')
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_what_is_not_supported_on_an_embed_says_so(): void
    {
        $this->rest('GET', self::POSTS.'?select=title,author(name)&author.limit=1')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST100');

        $this->rest('GET', self::AUTHORS.'?select=name,posts(title)&posts.offset=1')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST100');

        // A write never ignores a filter it cannot apply.
        $this->actingAsUser('user');
        $this->rest('DELETE', self::AUTHORS.'?name=eq.Ann&posts.title=eq.A1')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST100');
        $this->assertDatabaseHas(self::AUTHORS, ['name' => 'Ann']);
    }
}
