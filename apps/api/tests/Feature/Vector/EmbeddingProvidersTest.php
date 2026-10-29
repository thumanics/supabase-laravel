<?php

declare(strict_types=1);

namespace Tests\Feature\Vector;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use SupabaseLaravel\Vector\Contracts\EmbeddingProvider;
use SupabaseLaravel\Vector\Embeddings\EmbeddingManager;
use SupabaseLaravel\Vector\Embeddings\FakeEmbeddingProvider;
use SupabaseLaravel\Vector\Embeddings\OllamaEmbeddingProvider;
use SupabaseLaravel\Vector\Embeddings\OpenAiEmbeddingProvider;
use SupabaseLaravel\Vector\Embeddings\VectorLiteral;
use SupabaseLaravel\Vector\Exceptions\EmbeddingException;
use Tests\TestCase;

/**
 * The embedding drivers: fake (deterministic, for tests), Ollama and any
 * OpenAI-compatible server (HTTP, faked here). No database involved.
 */
class EmbeddingProvidersTest extends TestCase
{
    public function test_the_fake_provider_is_deterministic_normalised_and_word_sensitive(): void
    {
        $provider = new FakeEmbeddingProvider(256);

        [$cake, $again, $bike, $empty] = $provider->embed(['Chocolate cake with cocoa', 'chocolate CAKE, with cocoa!', 'bicycle chain and brakes', '   ']);

        $this->assertCount(256, $cake);
        $this->assertSame($cake, $again, 'case and punctuation do not matter');
        $this->assertEqualsWithDelta(1.0, $this->norm($cake), 1e-9);
        $this->assertSame(array_fill(0, 256, 0.0), $empty);
        $this->assertGreaterThan($this->dot($cake, $bike), $this->dot($cake, $provider->embed(['a cocoa cake'])[0]), 'shared words bring texts closer');
        $this->assertSame([], $provider->embed([]));
    }

    public function test_the_manager_resolves_the_configured_drivers(): void
    {
        config(['vector.default' => 'fake', 'vector.drivers.fake.dimensions' => 8]);
        config(['vector.drivers.ollama_small' => ['driver' => 'ollama', 'url' => 'http://ollama.test/', 'model' => 'all-minilm']]);
        app()->forgetInstance(EmbeddingManager::class);
        $manager = app(EmbeddingManager::class);

        $this->assertInstanceOf(FakeEmbeddingProvider::class, $manager->driver());
        $this->assertCount(8, $manager->embed(['x'])[0]);
        $this->assertInstanceOf(OllamaEmbeddingProvider::class, $manager->driver('ollama'));
        $this->assertInstanceOf(OllamaEmbeddingProvider::class, $manager->driver('ollama_small'));
        $this->assertInstanceOf(OpenAiEmbeddingProvider::class, $manager->driver('openai'));
        $this->assertSame($manager, app(EmbeddingProvider::class));

        $this->expectException(\InvalidArgumentException::class);
        $manager->driver('unknown');
    }

    public function test_ollama_posts_a_batch_to_api_embed(): void
    {
        Http::fake(['http://ollama.test/api/embed' => Http::response(['model' => 'nomic-embed-text', 'embeddings' => [[0.1, 0.2], [0.3, 0.4]]])]);
        $provider = new OllamaEmbeddingProvider(Http::getFacadeRoot(), 'http://ollama.test/', 'nomic-embed-text');

        $this->assertSame([[0.1, 0.2], [0.3, 0.4]], $provider->embed(['a', 'b']));

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://ollama.test/api/embed'
            && $request->method() === 'POST'
            && $request->data() === ['model' => 'nomic-embed-text', 'input' => ['a', 'b']]);
    }

    public function test_openai_posts_to_embeddings_with_the_key_and_keeps_the_order_of_the_answer(): void
    {
        Http::fake(['https://llm.test/v1/embeddings' => Http::response(['data' => [
            ['object' => 'embedding', 'index' => 1, 'embedding' => [3, 4]],
            ['object' => 'embedding', 'index' => 0, 'embedding' => [1, 2]],
        ]])]);
        $provider = new OpenAiEmbeddingProvider(Http::getFacadeRoot(), 'https://llm.test/v1', 'text-embedding-3-small', 'sk-test', 2);

        $this->assertSame([[1.0, 2.0], [3.0, 4.0]], $provider->embed(['a', 'b']));

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://llm.test/v1/embeddings'
            && $request->hasHeader('Authorization', 'Bearer sk-test')
            && $request->data() === ['model' => 'text-embedding-3-small', 'input' => ['a', 'b'], 'encoding_format' => 'float', 'dimensions' => 2]);
    }

    public function test_a_failing_or_malformed_answer_raises_an_embedding_exception(): void
    {
        Http::fake([
            'http://down.test/api/embed' => Http::response('model not found', 404),
            'http://short.test/api/embed' => Http::response(['embeddings' => [[0.1]]]),
            'http://junk.test/api/embed' => Http::response(['embeddings' => [[0.1], ['x']]]),
        ]);

        foreach (['down' => 'HTTP 404', 'short' => 'expected 2 embedding(s)', 'junk' => 'an embedding is not a list of numbers'] as $host => $reason) {
            try {
                (new OllamaEmbeddingProvider(Http::getFacadeRoot(), "http://{$host}.test", 'm'))->embed(['a', 'b']);
                $this->fail("{$host}: expected an EmbeddingException");
            } catch (EmbeddingException $exception) {
                $this->assertStringContainsString("Embedding provider [ollama]: {$reason}", $exception->getMessage());
            }
        }

        Http::fake(fn () => throw new ConnectionException('refused'));
        $this->expectException(EmbeddingException::class);
        $this->expectExceptionMessage('Embedding provider [openai]: refused');
        (new OpenAiEmbeddingProvider(Http::getFacadeRoot(), 'https://llm.test/v1', 'm'))->embed(['a']);
    }

    public function test_vector_literals_round_trip(): void
    {
        $this->assertSame('[0.5,-1,2.25]', VectorLiteral::encode([0.5, -1.0, 2.25]));
        $this->assertSame([0.5, -1.0, 2.25], VectorLiteral::decode('[0.5,-1,2.25]'));

        $this->expectException(\InvalidArgumentException::class);
        VectorLiteral::decode('{"a":1}');
    }

    /**
     * @param  list<float>  $vector
     */
    private function norm(array $vector): float
    {
        return sqrt($this->dot($vector, $vector));
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private function dot(array $a, array $b): float
    {
        return array_sum(array_map(fn (float $x, float $y): float => $x * $y, $a, $b));
    }
}
