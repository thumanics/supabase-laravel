<?php

declare(strict_types=1);

namespace Tests\Feature\Vector;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orion\Http\Requests\Request as OrionRequest;
use Orion\Http\Resources\Resource as OrionResource;
use SupabaseLaravel\Vector\Facades\Vector;
use SupabaseLaravel\Vector\Indexing\EmbeddedTableRegistry;
use Tests\Feature\Rest\RestTestCase;

/**
 * Shared fixture of the vector tests: the `vector_articles` example table
 * (`title` + `content` embedded into `embedding vector(64)` by the fake
 * provider), owned per row by a PostgreSQL policy, created inside the test
 * transaction, exposed on /rest/v1 and declared in `vector.tables`.
 *
 * The whole class is skipped on a PostgreSQL server without pgvector: the
 * suite stays green there, the vector features are simply not exercised.
 */
abstract class VectorTestCase extends RestTestCase
{
    public const ARTICLES = 'vector_articles';

    public const DIMENSIONS = 64;

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';

        $app->booting(function () use ($app): void {
            $app['config']->set('rest.resources.'.self::ARTICLES, [
                'model' => Article::class,
                'policy' => ArticlePolicy::class,
                'request' => OrionRequest::class,
                'resource' => OrionResource::class,
                'filterable' => ['id', 'user_id', 'topic'],
                'sortable' => ['id'],
            ]);
            $app['config']->set('vector.default', 'fake');
            $app['config']->set('vector.drivers.fake.dimensions', self::DIMENSIONS);
            $app['config']->set('vector.tables', [
                self::ARTICLES => [
                    'sources' => ['title', 'content'],
                    'column' => 'embedding',
                    'hash_column' => 'embedding_hash',
                    'dimensions' => self::DIMENSIONS,
                ],
            ]);
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! Vector::isInstalled()) {
            $this->markTestSkipped('pgvector is not installed on this PostgreSQL server (create extension vector).');
        }

        app(EmbeddedTableRegistry::class)->flush();
        $this->createArticlesTable();
    }

    /**
     * Created in the test transaction, rolled back with it.
     */
    protected function createArticlesTable(): void
    {
        Schema::create(self::ARTICLES, function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('title');
            $table->text('content')->nullable();
            $table->string('topic')->nullable();
            $table->vector('embedding', self::DIMENSIONS)->nullable();
            $table->string('embedding_hash', 64)->nullable();
            $table->hnswIndex('embedding', 'cosine');

            $table->enableRowLevelSecurity();
            $table->grantTo(['anon', 'authenticated']);
            $table->policy('vector_articles_owner')
                ->for('all')
                ->to('authenticated')
                ->usingAndCheck('(select auth.uid()) = user_id');
        });
    }

    /**
     * A row written with plain SQL: no Eloquent event, no embedding job.
     */
    protected function insertArticle(User $owner, string $title, ?string $content = null, ?string $topic = null): int
    {
        return (int) DB::table(self::ARTICLES)->insertGetId([
            'user_id' => $owner->id,
            'title' => $title,
            'content' => $content,
            'topic' => $topic,
        ]);
    }

    /**
     * @return object{embedding: ?string, embedding_hash: ?string}
     */
    protected function stored(int $id): object
    {
        /** @var object{embedding: ?string, embedding_hash: ?string} $row */
        $row = DB::table(self::ARTICLES)->where('id', $id)->first(['embedding', 'embedding_hash']);

        return $row;
    }
}
