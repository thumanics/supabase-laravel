<?php

declare(strict_types=1);

namespace Tests\Feature\Rest\Gap;

use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The filter operators Orion does not know: arrays, jsonb and ranges
 * (`cs cd ov sl sr nxl nxr adj`), full text (`fts plfts phfts wfts`),
 * regular expressions (`match imatch`) and `isdistinct`, alone, negated
 * and inside logic groups, exactly as supabase-js writes them.
 */
class RestGapOperatorsTest extends GapTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $author = $this->writeAuthor('Ann');
        $this->writePost($author, 'Alpha', ['tags' => '{a,b}', 'scores' => '{1,2}', 'meta' => '{"k":1,"t":["x"]}', 'period' => '[1,5)', 'body' => 'The quick brown fox jumps']);
        $this->writePost($author, 'Beta', ['tags' => '{b,c}', 'scores' => '{3}', 'meta' => '{"k":2}', 'period' => '[5,10)', 'body' => 'A lazy dog sleeps']);
        $this->writePost($author, 'Gamma', ['tags' => '{x}', 'scores' => '{9}', 'meta' => '{"k":1}', 'period' => '[20,30)', 'body' => 'Foxes and dogs']);
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('filters')]
    public function test_extended_operators(string $filter, array $expected): void
    {
        $this->assertSame($expected, $this->titles($filter));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function filters(): array
    {
        return [
            'cs on text[] (supabase-js contains)' => ['tags=cs.{a,b}', ['Alpha']],
            'cs one element' => ['tags=cs.{b}', ['Alpha', 'Beta']],
            'cd on text[] (containedBy)' => ['tags=cd.{a,b,c}', ['Alpha', 'Beta']],
            'ov on text[] (overlaps)' => ['tags=ov.{c,x}', ['Beta', 'Gamma']],
            'cs on int[]' => ['scores=cs.{1}', ['Alpha']],
            'ov on int[]' => ['scores=ov.{3,9}', ['Beta', 'Gamma']],
            'cs on jsonb' => ['meta=cs.{"k":1}', ['Alpha', 'Gamma']],
            'cs on jsonb, url encoded' => ['meta=cs.'.rawurlencode('{"t":["x"]}'), ['Alpha']],
            'ov on a range' => ['period=ov.[4,6)', ['Alpha', 'Beta']],
            'sl (rangeLt)' => ['period=sl.[10,12)', ['Alpha', 'Beta']],
            'sr (rangeGt)' => ['period=sr.[10,12)', ['Gamma']],
            'nxl (rangeGte)' => ['period=nxl.[5,7)', ['Beta', 'Gamma']],
            'nxr (rangeLte)' => ['period=nxr.[5,7)', ['Alpha']],
            'adj (rangeAdjacent)' => ['period=adj.[10,20)', ['Beta', 'Gamma']],
            'fts with a configuration' => ['body=fts(english).fox', ['Alpha', 'Gamma']],
            'fts without configuration' => ['body=fts.lazy', ['Beta']],
            'fts on a tsvector column' => ['search=fts(english).foxes', ['Alpha', 'Gamma']],
            'wfts on a tsvector column' => ['search=wfts(english).dogs%20-lazy', ['Gamma']],
            'plfts' => ['body=plfts(english).quick%20fox', ['Alpha']],
            'phfts' => ['body=phfts(english).brown%20fox', ['Alpha']],
            'wfts' => ['body=wfts(english).fox%20-quick', ['Gamma']],
            'not.fts' => ['body=not.fts(english).fox', ['Beta']],
            'match' => ['title=match.^A', ['Alpha']],
            'imatch' => ['title=imatch.^g', ['Gamma']],
            'isdistinct' => ['title=isdistinct.Alpha', ['Beta', 'Gamma']],
            'not.cs' => ['tags=not.cs.{b}', ['Gamma']],
            'or with an array literal' => ['or=(title.eq.Gamma,tags.cs.{a,b})', ['Alpha', 'Gamma']],
            'or with a quoted range' => ['or=(title.eq.Beta,period.ov."[1,3)")', ['Alpha', 'Beta']],
            'not.or (De Morgan)' => ['not.or=(tags.cs.{b},title.eq.Gamma)', []],
            'and with full text' => ['and=(tags.cs.{b},body.fts(english).dog)', ['Beta']],
            'next to an Orion filter' => ['title=eq.Alpha&tags=cs.{a}', ['Alpha']],
            'basic operators inside a compiled group' => ['or=(title.in.(Beta,Gamma),scores.cs.{1})&published=is.true', ['Alpha', 'Beta', 'Gamma']],
            'like and is inside a compiled group' => ['and=(title.like.*a,body.not.is.null,tags.ov.{a,x})', ['Alpha', 'Gamma']],
            'in with null inside a compiled group' => ['or=(body.in.(null,x),tags.cs.{x})', ['Gamma']],
        ];
    }

    /**
     * The same filters as supabase-js puts them on the wire: URLSearchParams
     * percent-encodes the punctuation and writes a space as `+`.
     */
    public function test_the_encoded_query_strings_of_supabase_js(): void
    {
        $this->assertSame(['Alpha'], $this->titles('tags=cs.%7Ba%2Cb%7D'));
        $this->assertSame(['Alpha', 'Gamma'], $this->titles('meta=cs.%7B%22k%22%3A1%7D'));
        $this->assertSame(['Alpha', 'Gamma'], $this->titles('or=%28title.eq.Gamma%2Ctags.cs.%7Ba%2Cb%7D%29'));
        $this->assertSame(['Alpha', 'Gamma'], $this->titles('body=fts%28english%29.fox'));
        $this->assertSame(['Gamma'], $this->titles('search=wfts%28english%29.fox+-quick'));
        $this->assertSame(['Alpha', 'Beta'], $this->titles('period=ov.%5B4%2C6%29'));

        $response = $this->rest('GET', self::AUTHORS.'?select=*%2Cposts%21inner%28*%29&posts.tags=cs.%7Bx%7D')->assertOk();
        $this->assertSame(['Ann'], $this->column($response, 'name'));
        $this->assertSame(['Gamma'], array_column($response->json('0.posts'), 'title'));
    }

    public function test_a_logic_tree_deeper_than_orion_allows_is_refused(): void
    {
        config(['orion.search.max_nested_depth' => 1]);

        $this->rest('GET', self::POSTS.'?or=(title.eq.Alpha,and(tags.cs.{x},title.eq.Gamma))')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST100');

        config(['orion.search.max_nested_depth' => 2]);

        $this->assertSame(['Alpha', 'Gamma'], $this->titles('or=(title.eq.Alpha,and(tags.cs.{x},title.eq.Gamma))'));
    }

    public function test_the_column_whitelists_apply_to_the_extended_operators(): void
    {
        $this->rest('GET', self::POSTS.'?user_id=cs.{1}')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');

        $this->rest('GET', self::POSTS.'?or=(title.eq.Alpha,user_id.isdistinct.1)')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');

        $this->rest('GET', self::POSTS.'?nope=cs.{a}')
            ->assertStatus(400)
            ->assertJsonPath('code', '42703');
    }

    public function test_values_and_configurations_are_bound_never_interpolated(): void
    {
        $this->assertSame([], $this->titles('title=match.'.rawurlencode("'; drop table gap_posts; --")));
        $this->assertSame([], $this->titles('tags=cs.'.rawurlencode('{"a\'); drop table gap_posts; --"}')));
        $this->assertTrue(Schema::hasTable(self::POSTS));

        $this->rest('GET', self::POSTS.'?body=fts('.rawurlencode("english');select pg_sleep(5);--").').fox')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST100');

        // A configuration PostgreSQL does not know: its own error, not SQL.
        $this->rest('GET', self::POSTS.'?body=fts(klingon).fox')
            ->assertStatus(400)
            ->assertJsonPath('code', '42704');

        // A literal of the wrong shape is refused by the column's type.
        $this->rest('GET', self::POSTS.'?scores=cs.{a}')
            ->assertStatus(400)
            ->assertJsonPath('code', '22P02');

        $this->rest('GET', self::POSTS.'?title=eq(any).{a}')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST100');
    }

    public function test_row_level_security_still_hides_rows(): void
    {
        $owner = $this->makeUser('user');
        $this->writePost($this->writeAuthor('Bob'), 'Draft', ['tags' => '{a,b}', 'published' => false, 'user_id' => $owner->id]);

        $this->assertSame(['Alpha'], $this->titles('tags=cs.{a,b}'), 'anon reads the published posts only');

        Sanctum::actingAs($owner, ['*'], 'sanctum');
        $this->assertSame(['Alpha', 'Draft'], $this->titles('tags=cs.{a,b}'));

        Sanctum::actingAs($this->makeUser('user'), ['*'], 'sanctum');
        $this->assertSame(['Alpha'], $this->titles('tags=cs.{a,b}'));
    }

    public function test_a_delete_is_targeted_by_an_extended_filter(): void
    {
        $owner = $this->makeUser('user');
        $this->writePost($this->writeAuthor('Bob'), 'Mine', ['tags' => '{zap}', 'user_id' => $owner->id]);
        Sanctum::actingAs($owner, ['*'], 'sanctum');

        $this->rest('DELETE', self::POSTS.'?select=title&tags=cs.{zap}', null, ['Prefer' => 'return=representation'])
            ->assertOk()
            ->assertExactJson([['title' => 'Mine']]);

        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $this->titles('published=is.true'));
    }
}
