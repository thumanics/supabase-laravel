<?php

declare(strict_types=1);

namespace Tests\Feature\Rest\Gap;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What a query string must never reach: a method of the model that is not
 * a relation (`select=save(id)`), a statement without a time limit, a
 * regular expression of any length.
 */
class RestGapHardeningTest extends GapTestCase
{
    /** @var list<string> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();

        $ann = $this->writeAuthor('Ann');
        $this->writePost($ann, 'Alpha');

        foreach (['saving', 'creating', 'updating', 'deleting'] as $event) {
            GapAuthor::{$event}(function () use ($event): void {
                $this->events[] = $event;
            });
        }

        DB::unprepared("create function gap_timeout() returns text language sql stable as 'select current_setting(''statement_timeout'')'");
        $this->events = [];
    }

    protected function tearDown(): void
    {
        GapAuthor::flushEventListeners();

        parent::tearDown();
    }

    protected function functions(): array
    {
        return parent::functions() + ['gap_timeout' => ['volatility' => 'stable', 'public' => true]];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function methodProvider(): array
    {
        return [
            'save' => ['save(id)'],
            'touch' => ['touch(id)'],
            'push' => ['push(id)'],
            'delete' => ['delete(id)'],
            'fresh' => ['fresh(id)'],
            'a method as the hint' => ['posts!save(*)'],
            'a method under a relation' => ['posts(id,save(id))'],
            'an alias of a method' => ['p:touch(id)'],
        ];
    }

    #[DataProvider('methodProvider')]
    public function test_an_embed_never_calls_a_method_that_is_not_a_relation(string $embed): void
    {
        $authors = DB::table(self::AUTHORS)->count();
        $posts = DB::table(self::POSTS)->count();

        $this->rest('GET', self::AUTHORS.'?select=id,'.rawurlencode($embed))
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST200');

        $this->assertSame([], $this->events, 'no method of the model ran');
        $this->assertSame($authors, DB::table(self::AUTHORS)->count());
        $this->assertSame($posts, DB::table(self::POSTS)->count());
    }

    /**
     * A write that answers `return=representation` embeds too: the name is
     * refused before the row is written.
     */
    #[DataProvider('methodProvider')]
    public function test_a_write_never_calls_a_method_that_is_not_a_relation(string $embed): void
    {
        $this->actingAsUser('user');
        $id = (int) DB::table(self::AUTHORS)->value('id');
        $select = '?select=id,'.rawurlencode($embed);
        $representation = ['Prefer' => 'return=representation'];

        $this->rest('POST', self::AUTHORS.$select, ['name' => 'Bob'], $representation)
            ->assertStatus(400)->assertJsonPath('code', 'PGRST200');
        $this->rest('PATCH', self::AUTHORS.$select.'&id=eq.'.$id, ['name' => 'Renamed'], $representation)
            ->assertStatus(400)->assertJsonPath('code', 'PGRST200');
        $this->rest('DELETE', self::AUTHORS.$select.'&id=eq.'.$id, null, $representation)
            ->assertStatus(400)->assertJsonPath('code', 'PGRST200');

        $this->assertSame([], $this->events, 'no method of the model ran');
        $this->assertSame(['Ann'], DB::table(self::AUTHORS)->pluck('name')->all());
    }

    public function test_a_declared_relation_is_still_embedded(): void
    {
        $this->rest('GET', self::AUTHORS.'?select=name,posts(title)')
            ->assertOk()
            ->assertJsonPath('0.posts.0.title', 'Alpha');
        $this->rest('GET', self::AUTHORS.'?select=name,written:gap_posts!posts(title)')
            ->assertOk()
            ->assertJsonPath('0.written.0.title', 'Alpha');
    }

    public function test_every_request_runs_with_a_statement_timeout(): void
    {
        config(['rest.statement_timeout_ms' => 1234]);

        // The timeout of the role wins (rls.role_timeouts: anon 3s).
        $this->assertSame('3s', $this->rest('GET', 'rpc/gap_timeout')->assertOk()->json());

        // A role without one gets rest.statement_timeout_ms.
        config(['rls.role_timeouts.anon.statement_timeout' => null]);
        $this->assertSame('1234ms', $this->rest('GET', 'rpc/gap_timeout')->assertOk()->json());

        DB::statement("set local statement_timeout = '0'");
        $this->rest('GET', self::POSTS.'?select=title')->assertOk();
        // The test transaction is the outer one: what the request set is still there.
        $this->assertSame('1234ms', DB::selectOne("select current_setting('statement_timeout') as value")->value);

        config(['rest.statement_timeout_ms' => 0]);
        DB::statement("set local statement_timeout = '0'");
        $this->rest('GET', self::POSTS.'?select=title')->assertOk();
        $this->assertSame('0', DB::selectOne("select current_setting('statement_timeout') as value")->value, '0 turns the limit off');
    }

    public function test_a_regular_expression_longer_than_the_limit_is_refused(): void
    {
        $this->assertSame(['Alpha'], $this->titles('title=match.'.str_repeat('A', 1).'lpha'));
        $this->assertSame(['Alpha'], $this->titles('title=imatch.'.rawurlencode('^('.str_repeat('a|', 126).'a)')));

        foreach (['match', 'imatch', 'not.match'] as $operator) {
            $this->rest('GET', self::POSTS.'?select=title&title='.$operator.'.'.str_repeat('a', 257))
                ->assertStatus(400)
                ->assertJsonPath('code', 'PGRST100');
        }
        $this->rest('GET', self::POSTS.'?select=title&or=(title.imatch.'.str_repeat('a', 257).',title.eq.Alpha)')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST100');
        $this->rest('GET', self::AUTHORS.'?select=name,posts(title)&posts.title=match.'.str_repeat('a', 257))
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST100');
    }
}
