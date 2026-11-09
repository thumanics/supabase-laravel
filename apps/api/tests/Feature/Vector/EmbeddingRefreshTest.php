<?php

declare(strict_types=1);

namespace Tests\Feature\Vector;

use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Vector\Contracts\EmbeddingProvider;
use SupabaseLaravel\Vector\Embeddings\EmbeddingManager;
use SupabaseLaravel\Vector\Embeddings\FakeEmbeddingProvider;
use SupabaseLaravel\Vector\Embeddings\VectorLiteral;
use SupabaseLaravel\Vector\Exceptions\EmbeddingException;
use SupabaseLaravel\Vector\Indexing\EmbeddedTableRegistry;
use SupabaseLaravel\Vector\Indexing\RefreshOutcome;
use SupabaseLaravel\Vector\Indexing\RefreshRowEmbedding;
use SupabaseLaravel\Vector\Jobs\RefreshEmbedding;

/**
 * Embeddings kept up to date by a job: dispatched after the commit when a
 * source column of an embedded table changes, computed under the service
 * role, skipped when the source text did not change (stored hash).
 */
class EmbeddingRefreshTest extends VectorTestCase
{
    public function test_a_created_row_queues_one_refresh_on_the_embeddings_queue(): void
    {
        Bus::fake([RefreshEmbedding::class]);
        $member = $this->makeUser('user');

        $article = Article::create(['user_id' => $member->id, 'title' => 'Hello', 'content' => 'world']);

        Bus::assertDispatched(RefreshEmbedding::class, fn (RefreshEmbedding $job): bool => $job->table === self::ARTICLES
            && $job->key === $article->id
            && $job->force === false
            && $job->queue === 'embeddings');
        Bus::assertDispatchedTimes(RefreshEmbedding::class, 1);
    }

    public function test_only_a_change_of_a_source_column_queues_a_refresh(): void
    {
        $member = $this->makeUser('user');
        $article = Article::create(['user_id' => $member->id, 'title' => 'Hello', 'content' => 'world']);

        Bus::fake([RefreshEmbedding::class]);

        $article->update(['topic' => 'greetings']);
        Bus::assertNotDispatched(RefreshEmbedding::class);

        $article->update(['title' => 'Hello']);
        Bus::assertNotDispatched(RefreshEmbedding::class);

        $article->update(['content' => 'there']);
        Bus::assertDispatchedTimes(RefreshEmbedding::class, 1);
    }

    public function test_the_refresh_waits_for_the_commit_and_a_rolled_back_write_computes_nothing(): void
    {
        $spy = $this->spyProvider();
        $member = $this->makeUser('user');

        try {
            DB::transaction(function () use ($member): void {
                Article::create(['user_id' => $member->id, 'title' => 'Hello', 'content' => 'world']);

                throw new \RuntimeException('abandon');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $spy->texts, 'nothing was embedded for the abandoned write');

        $article = DB::transaction(function () use ($member, $spy): Article {
            $article = Article::create(['user_id' => $member->id, 'title' => 'Hello', 'content' => 'world']);
            $this->assertSame([], $spy->texts, 'not before the commit');

            return $article;
        });

        $this->assertSame(["Hello\n\nworld"], $spy->texts, 'once, after the commit');
        $this->assertNotNull($this->stored($article->id)->embedding);
    }

    public function test_tables_outside_the_configuration_queue_nothing(): void
    {
        Bus::fake([RefreshEmbedding::class]);

        $this->makeUser('user');
        $this->categories(['Alpha']);

        Bus::assertNotDispatched(RefreshEmbedding::class);
    }

    public function test_the_job_writes_the_vector_of_the_sources_and_their_hash(): void
    {
        $member = $this->makeUser('user');
        $id = $this->insertArticle($member, 'Hello', 'world');
        $this->assertNull($this->stored($id)->embedding);

        $this->assertSame(RefreshOutcome::Updated, $this->runJob($id));

        $stored = $this->stored($id);
        $this->assertSame(hash('sha256', "Hello\n\nworld"), $stored->embedding_hash);
        $this->assertEqualsWithDelta((new FakeEmbeddingProvider(self::DIMENSIONS))->embed(["Hello\n\nworld"])[0], VectorLiteral::decode((string) $stored->embedding), 1e-6);
    }

    public function test_nothing_is_recomputed_when_the_source_text_did_not_change(): void
    {
        $member = $this->makeUser('user');
        $id = $this->insertArticle($member, 'Hello', 'world');
        $this->assertSame(RefreshOutcome::Updated, $this->runJob($id));

        DB::table(self::ARTICLES)->where('id', $id)->update(['embedding' => null]);

        $this->assertSame(RefreshOutcome::Unchanged, $this->runJob($id));
        $this->assertNull($this->stored($id)->embedding, 'same hash: the provider was not asked again');

        $this->assertSame(RefreshOutcome::Updated, $this->runJob($id, force: true));
        $this->assertNotNull($this->stored($id)->embedding, '--force recomputes');
    }

    public function test_empty_sources_clear_the_embedding_and_a_missing_row_is_reported(): void
    {
        $member = $this->makeUser('user');
        $id = $this->insertArticle($member, '  ', null);

        $this->assertSame(RefreshOutcome::Cleared, $this->runJob($id));
        $stored = $this->stored($id);
        $this->assertNull($stored->embedding);
        $this->assertSame(hash('sha256', ''), $stored->embedding_hash);

        $this->assertSame(RefreshOutcome::Missing, $this->runJob(999_999));
        $this->assertSame(RefreshOutcome::Missing, $this->runJob($id, table: 'not_configured'));
    }

    public function test_the_job_runs_under_the_service_role_and_sees_every_row(): void
    {
        $owner = $this->makeUser('user');
        $id = $this->insertArticle($owner, 'Private', 'note');
        $this->actingAsUser('user');

        $this->assertSame(RefreshOutcome::Updated, $this->runJob($id));
        $this->assertNotNull($this->stored($id)->embedding);
    }

    public function test_a_vector_of_the_wrong_dimension_is_refused_before_any_write(): void
    {
        config(['vector.drivers.fake.dimensions' => 8]);
        app()->forgetInstance(EmbeddingManager::class);
        $member = $this->makeUser('user');
        $id = $this->insertArticle($member, 'Hello', 'world');

        try {
            $this->runJob($id);
            $this->fail('expected an EmbeddingException');
        } catch (EmbeddingException $exception) {
            $this->assertSame(self::ARTICLES.'.embedding expects 64 dimensions, the provider returned 8.', $exception->getMessage());
        }

        $this->assertNull($this->stored($id)->embedding_hash);
    }

    public function test_a_wrong_dimension_fails_the_queued_job_at_once_instead_of_retrying(): void
    {
        config(['vector.drivers.fake.dimensions' => 8]);
        app()->forgetInstance(EmbeddingManager::class);
        $id = $this->insertArticle($this->makeUser('user'), 'Hello', 'world');

        $queued = $this->createMock(QueueJob::class);
        $queued->expects($this->once())->method('fail')->with($this->isInstanceOf(EmbeddingException::class));
        $job = new RefreshEmbedding(self::ARTICLES, $id);
        $job->setJob($queued);

        $this->expectException(EmbeddingException::class);
        $job->handle(app(EmbeddedTableRegistry::class), app(RefreshRowEmbedding::class));
    }

    public function test_the_sync_command_catches_up_the_stale_rows(): void
    {
        $member = $this->makeUser('user');
        $fresh = $this->insertArticle($member, 'Fresh', 'already embedded');
        $this->runJob($fresh);
        $this->insertArticle($member, 'Stale', 'written with plain SQL');
        $this->insertArticle($member, '', null);

        $this->artisan('vector:sync', ['table' => self::ARTICLES])
            ->expectsOutputToContain(self::ARTICLES.'.embedding: 0 queued, 1 unchanged, 1 updated, 1 cleared, 0 missing')
            ->assertSuccessful();

        $this->assertSame(2, DB::table(self::ARTICLES)->whereNotNull('embedding')->count());

        Bus::fake([RefreshEmbedding::class]);
        $this->artisan('vector:sync', ['--queue' => true, '--force' => true])->assertSuccessful();
        Bus::assertDispatchedTimes(RefreshEmbedding::class, 3);
        Bus::assertDispatched(RefreshEmbedding::class, fn (RefreshEmbedding $job): bool => $job->force);

        $this->artisan('vector:sync', ['table' => 'nope'])->assertFailed();
    }

    public function test_nothing_runs_when_the_package_is_disabled(): void
    {
        config(['vector.enabled' => false]);
        $member = $this->makeUser('user');

        $id = $this->insertArticle($member, 'Hello', 'world');
        $this->assertSame(RefreshOutcome::Unchanged, $this->runJob($id));
        $this->assertNull($this->stored($id)->embedding_hash);

        Bus::fake([RefreshEmbedding::class]);
        Article::create(['user_id' => $member->id, 'title' => 'Hello', 'content' => 'world']);
        Bus::assertNotDispatched(RefreshEmbedding::class);
    }

    /**
     * Runs the job the way the worker does (handle() with its dependencies).
     */
    private function runJob(int $key, bool $force = false, string $table = self::ARTICLES): RefreshOutcome
    {
        $job = new RefreshEmbedding($table, $key, $force);

        return $job->handle(app(EmbeddedTableRegistry::class), app(RefreshRowEmbedding::class));
    }

    /**
     * A default driver that records the texts it was asked to embed.
     *
     * @return EmbeddingProvider&object{texts: list<string>}
     */
    private function spyProvider(): EmbeddingProvider
    {
        $spy = new class implements EmbeddingProvider
        {
            /** @var list<string> */
            public array $texts = [];

            public function embed(array $texts): array
            {
                $this->texts = [...$this->texts, ...$texts];

                return (new FakeEmbeddingProvider(VectorTestCase::DIMENSIONS))->embed($texts);
            }
        };

        app(EmbeddingManager::class)->extend('spy', fn (): EmbeddingProvider => $spy);
        config(['vector.drivers.spy' => ['driver' => 'spy'], 'vector.default' => 'spy']);

        return $spy;
    }
}
