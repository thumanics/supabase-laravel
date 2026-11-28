<?php

declare(strict_types=1);

namespace Tests\Feature\Rest\Gap;

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orion\Http\Requests\Request as OrionRequest;
use Orion\Http\Resources\Resource as OrionResource;
use Tests\Feature\Rest\RestTestCase;

/**
 * Fixture of what supabase-js `from()` / `rpc()` sends beyond the basic
 * dialect: two tables created inside the test transaction,
 *
 *   gap_authors(id, name)
 *   gap_posts(id, author_id, reviewer_id, user_id, title, body, tags text[],
 *             scores int[], meta jsonb, period int4range, published)
 *
 * both public and protected by PostgreSQL policies only (the Orion policy
 * allows everything): `anon` reads the published posts, `authenticated`
 * the published ones and its own. A few SQL functions are created next to
 * them and declared in `rest.functions`.
 */
abstract class GapTestCase extends RestTestCase
{
    public const AUTHORS = 'gap_authors';

    public const POSTS = 'gap_posts';

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../../bootstrap/app.php';

        $app->booting(function () use ($app): void {
            $app['config']->set('rest.resources.'.self::AUTHORS, [
                'model' => GapAuthor::class,
                'policy' => OpenPolicy::class,
                'request' => OrionRequest::class,
                'resource' => OrionResource::class,
                'public' => true,
                'filterable' => ['name', 'posts.title', 'posts.tags', 'posts.published'],
                'sortable' => ['name', 'posts.title'],
                'includes' => ['posts', 'reviews'],
            ]);
            $app['config']->set('rest.resources.'.self::POSTS, [
                'model' => GapPost::class,
                'policy' => OpenPolicy::class,
                'request' => OrionRequest::class,
                'resource' => OrionResource::class,
                'public' => true,
                'filterable' => ['title', 'body', 'search', 'tags', 'scores', 'meta', 'period', 'published', 'author_id'],
                'sortable' => ['title'],
                'includes' => ['author', 'reviewer'],
            ]);
            $app['config']->set('rest.functions', $this->functions());
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    /**
     * `rest.functions` of the fixture (the routes of the public ones are
     * registered at boot).
     *
     * @return array<string, array<string, mixed>>
     */
    protected function functions(): array
    {
        return [
            'gap_whoami' => ['volatility' => 'stable', 'public' => true],
            'gap_add' => ['arguments' => ['a' => 'integer', 'b' => 'integer'], 'optional' => ['b'], 'volatility' => 'immutable', 'public' => true],
            'gap_count_posts' => ['volatility' => 'stable', 'public' => true],
            'gap_posts_by_tag' => [
                'arguments' => ['tag'],
                'volatility' => 'stable',
                'returns' => 'setof',
                'columns' => ['id', 'title', 'published'],
                'public' => true,
            ],
            'gap_numbers' => ['arguments' => ['n' => 'integer'], 'volatility' => 'immutable', 'returns' => 'setof'],
            'gap_join' => ['arguments' => ['items' => 'text[]'], 'volatility' => 'immutable'],
            'gap_echo' => ['arguments' => ['payload' => 'jsonb'], 'volatility' => 'immutable'],
            'gap_note' => ['arguments' => ['note'], 'returns' => 'void'],
            'gap_rename' => ['arguments' => ['post_id' => 'bigint', 'new_title' => 'text']],
            // Declared stable, VOLATILE in the database.
            'gap_mislabelled' => ['volatility' => 'stable'],
            'gap_unswitched' => ['volatility' => 'stable', 'role_switch' => false],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        $this->createFunctions();
    }

    protected function createTables(): void
    {
        Schema::create(self::AUTHORS, function (Blueprint $table): void {
            $table->id();
            $table->string('name');

            $table->enableRowLevelSecurity();
            $table->grantTo(['anon', 'authenticated']);
            $table->policy('gap_authors_read')->for('select')->to(['anon', 'authenticated'])->using('true');
        });

        Schema::create(self::POSTS, function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('author_id');
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('title');
            $table->text('body')->nullable();
            $table->boolean('published')->default(true);

            $table->enableRowLevelSecurity();
            $table->grantTo(['anon', 'authenticated']);
            $table->policy('gap_posts_public')->for('select')->to(['anon', 'authenticated'])->using('published');
            $table->policy('gap_posts_owner')->for('all')->to('authenticated')->usingAndCheck('(select auth.uid()) = user_id');
        });

        DB::unprepared('alter table '.self::POSTS.' add column tags text[], add column scores integer[], add column meta jsonb, add column period int4range, add column search tsvector generated always as (to_tsvector(\'english\', coalesce(body, \'\'))) stored');
    }

    protected function createFunctions(): void
    {
        $posts = self::POSTS;

        DB::unprepared(<<<SQL
            create function gap_whoami() returns text language sql stable as 'select current_user::text';
            create function gap_add(a integer, b integer default 10) returns integer language sql immutable as 'select a + b';
            create function gap_count_posts() returns bigint language sql stable security invoker as 'select count(*) from {$posts}';
            create function gap_posts_by_tag(tag text) returns setof {$posts} language sql stable security invoker as 'select * from {$posts} where tags @> array[tag] order by id';
            create function gap_numbers(n integer) returns setof integer language sql immutable as 'select generate_series(1, n)';
            create function gap_join(items text[]) returns text language sql immutable as 'select array_to_string(items, ''|'')';
            create function gap_echo(payload jsonb) returns jsonb language sql immutable as 'select payload';
            create function gap_note(note text) returns void language sql volatile as 'select set_config(''gap.note'', note, true)';
            create function gap_rename(post_id bigint, new_title text) returns integer language sql volatile security invoker as 'with changed as (update {$posts} set title = new_title where id = post_id returning 1) select count(*)::integer from changed';
            create function gap_mislabelled() returns integer language sql volatile as 'select 1';
            create function gap_unswitched() returns text language sql stable as 'select current_user::text';
            create function gap_hidden() returns integer language sql stable as 'select 42';
            SQL);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function writeAuthor(string $name, array $attributes = []): GapAuthor
    {
        return GapAuthor::create(['name' => $name] + $attributes);
    }

    /**
     * A post written with the application's own role (no RLS). Arrays, the
     * JSON document and the range are given as PostgreSQL literals.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function writePost(GapAuthor $author, string $title, array $attributes = []): int
    {
        return (int) DB::table(self::POSTS)->insertGetId(['author_id' => $author->id, 'title' => $title] + $attributes);
    }

    /**
     * @return list<string>
     */
    protected function titles(string $query, string $key = 'title'): array
    {
        $response = $this->rest('GET', self::POSTS.'?select='.$key.'&order=title&'.$query)->assertOk();

        return array_map('strval', $this->column($response, $key));
    }
}
