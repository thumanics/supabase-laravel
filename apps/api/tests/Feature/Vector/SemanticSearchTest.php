<?php

declare(strict_types=1);

namespace Tests\Feature\Vector;

use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Vector\Embeddings\FakeEmbeddingProvider;
use SupabaseLaravel\Vector\Embeddings\VectorLiteral;

/**
 * The phase 8 criterion: a semantic search works on an example table.
 * A row inserted through /rest/v1 gets its embedding from the queued job
 * (sync queue in tests, after the commit of the request), and
 * POST /rest/v1/rpc/match_vector_articles returns it first; a row the RLS
 * policies hide never comes back, however similar it is.
 * https://supabase.com/docs/guides/ai/semantic-search
 */
class SemanticSearchTest extends VectorTestCase
{
    private const MATCH = 'rpc/match_'.self::ARTICLES;

    public function test_a_row_inserted_through_the_api_is_embedded_and_found_by_a_semantic_search(): void
    {
        $member = $this->actingAsUser('user');

        $this->rest('POST', self::ARTICLES, [
            ['user_id' => $member->id, 'title' => 'Chocolate cake recipe', 'content' => 'Flour, sugar, cocoa, eggs and butter baked for forty minutes.'],
            ['user_id' => $member->id, 'title' => 'Quarterly sales report', 'content' => 'Revenue grew, margins are stable, forecasts are cautious.'],
            ['user_id' => $member->id, 'title' => 'Bicycle maintenance', 'content' => 'Oil the chain, check the brakes and inflate the tyres.'],
        ])->assertStatus(201);

        $this->assertSame(3, DB::table(self::ARTICLES)->whereNotNull('embedding')->whereNotNull('embedding_hash')->count(), 'the job embedded every row after the commit');

        $response = $this->rest('POST', self::MATCH.'?select=id,title,similarity', [
            'query_text' => 'a cake recipe with chocolate and cocoa',
            'match_count' => 2,
        ]);

        $response->assertOk()->assertJsonCount(2);
        $this->assertSame('Chocolate cake recipe', $response->json('0.title'));
        $this->assertSame(['id', 'title', 'similarity'], array_keys($response->json('0')));
        $this->assertGreaterThan($response->json('1.similarity'), $response->json('0.similarity'), 'rows come ordered by similarity, best first');
        $this->assertEqualsWithDelta(1.0, $this->rest('POST', self::MATCH, ['query_text' => 'Chocolate cake recipe'."\n\n".'Flour, sugar, cocoa, eggs and butter baked for forty minutes.', 'match_count' => 1])->json('0.similarity'), 1e-6, 'the exact source text has a cosine similarity of 1');
    }

    public function test_a_row_hidden_by_row_level_security_never_matches(): void
    {
        $member = $this->actingAsUser('user');
        $other = $this->makeUser('user');

        $mine = Article::create(['user_id' => $member->id, 'title' => 'Garden tomatoes', 'content' => 'Water the tomato plants every morning.']);
        $theirs = Article::create(['user_id' => $other->id, 'title' => 'Chocolate cake recipe', 'content' => 'Flour, sugar, cocoa, eggs and butter.']);

        $this->assertNotNull($this->stored($theirs->id)->embedding, 'the embedding of the other member is computed under the service role');

        $response = $this->rest('POST', self::MATCH.'?select=id', ['query_text' => 'chocolate cake with cocoa and sugar']);

        $response->assertOk()->assertExactJson([['id' => $mine->id]]);

        $this->rest('POST', self::MATCH.'?select=id', ['query_text' => 'chocolate cake'], ['Prefer' => 'count=exact'])
            ->assertOk()
            ->assertHeader('Content-Range', '0-0/1');
    }

    public function test_the_query_can_be_a_vector_with_a_threshold_a_metric_and_filters(): void
    {
        $member = $this->actingAsUser('user');
        $cake = Article::create(['user_id' => $member->id, 'title' => 'Chocolate cake', 'content' => 'cocoa sugar butter', 'topic' => 'food']);
        $bike = Article::create(['user_id' => $member->id, 'title' => 'Bicycle brakes', 'content' => 'chain tyres oil', 'topic' => 'sport']);
        Article::create(['user_id' => $member->id, 'title' => 'Empty', 'content' => null, 'topic' => 'food']);

        $query = (new FakeEmbeddingProvider(self::DIMENSIONS))->embed(['Chocolate cake'."\n\n".'cocoa sugar butter'])[0];

        $response = $this->rest('POST', self::MATCH.'?select=id,similarity', ['query_embedding' => $query, 'match_threshold' => 0.99]);
        $response->assertOk()->assertJsonCount(1);
        $this->assertSame($cake->id, $response->json('0.id'));

        $this->rest('POST', self::MATCH.'?select=id&topic=eq.sport', ['query_embedding' => $query])
            ->assertOk()
            ->assertExactJson([['id' => $bike->id]]);

        $response = $this->rest('POST', self::MATCH.'?select=id,similarity', ['query_embedding' => $query, 'metric' => 'l2', 'match_count' => 1]);
        $response->assertOk();
        $this->assertSame($cake->id, $response->json('0.id'));
        $this->assertEqualsWithDelta(1.0, $response->json('0.similarity'), 1e-6, 'l2 similarity is 1 / (1 + distance)');

        $this->assertEqualsWithDelta($query, VectorLiteral::decode((string) $this->stored($cake->id)->embedding), 1e-6, 'pgvector stores single-precision floats');
    }

    public function test_a_single_object_is_returned_with_the_object_media_type(): void
    {
        $member = $this->actingAsUser('user');
        $article = Article::create(['user_id' => $member->id, 'title' => 'Only one', 'content' => 'single row']);

        $this->rest('POST', self::MATCH.'?select=id', ['query_text' => 'single row', 'match_count' => 1], ['Accept' => 'application/vnd.pgrst.object+json'])
            ->assertOk()
            ->assertExactJson(['id' => $article->id]);
    }

    public function test_a_vector_of_the_wrong_dimension_is_rejected_in_the_postgrest_format(): void
    {
        $this->actingAsUser('user');

        $this->rest('POST', self::MATCH, ['query_embedding' => [0.1, 0.2, 0.3]])
            ->assertStatus(400)
            ->assertJson([
                'code' => '22000',
                'message' => 'expected '.self::DIMENSIONS.' dimensions, not 3',
                'details' => json_encode(['query_embedding' => [self::ARTICLES.'.embedding is a vector('.self::DIMENSIONS.')']]),
                'hint' => null,
            ]);
    }

    public function test_invalid_arguments_are_reported_per_argument(): void
    {
        $this->actingAsUser('user');

        $response = $this->rest('POST', self::MATCH, ['query_embedding' => [1, 'x'], 'match_count' => 0, 'metric' => 'manhattan', 'match_threshold' => 'high']);

        $response->assertStatus(400)->assertJsonPath('code', '22023');
        $details = json_decode((string) $response->json('details'), true);
        $this->assertSame(['query_embedding', 'match_threshold', 'match_count', 'metric'], array_keys($details));

        $this->rest('POST', self::MATCH, [])
            ->assertStatus(400)
            ->assertJsonPath('code', '22023')
            ->assertJsonPath('details', json_encode(['query_embedding' => ['query_embedding or query_text is required']]));

        $this->rest('POST', self::MATCH, ['query_text' => 'x', 'order' => 'id'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'PGRST202');
    }

    public function test_only_match_functions_of_tables_with_a_vector_column_exist(): void
    {
        $this->actingAsUser('admin');

        $this->rest('POST', 'rpc/anything_else', ['x' => 1])
            ->assertStatus(404)
            ->assertJsonPath('code', 'PGRST202');

        $this->rest('POST', 'rpc/match_unknown_table', ['query_text' => 'x'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'PGRST202');

        $this->rest('POST', 'rpc/match_categories', ['query_text' => 'x'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'PGRST202')
            ->assertJsonPath('hint', "The table 'categories' has no vector column (pgvector).");

        $this->rest('POST', self::MATCH.'?order=id', ['query_text' => 'x'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST100');
    }

    public function test_a_guest_cannot_call_the_function_of_a_private_table(): void
    {
        $this->rest('POST', self::MATCH, ['query_text' => 'x'])->assertStatus(401);
    }
}
