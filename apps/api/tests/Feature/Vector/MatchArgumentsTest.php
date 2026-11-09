<?php

declare(strict_types=1);

namespace Tests\Feature\Vector;

use PHPUnit\Framework\Attributes\DataProvider;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Rpc\MatchArguments;
use SupabaseLaravel\Rest\Rpc\Metric;
use Tests\TestCase;

/**
 * Validation of the arguments of POST /rest/v1/rpc/match_{table}, before
 * any database work: the shape of Supabase's match_documents
 * (query_embedding, match_threshold, match_count) plus query_text, column
 * and metric. Errors use the PostgREST format with one message per argument.
 */
class MatchArgumentsTest extends TestCase
{
    public function test_defaults_and_coercions(): void
    {
        $arguments = MatchArguments::fromBody('match_documents', ['query_embedding' => [1, 0.5, -2]]);

        $this->assertSame([1.0, 0.5, -2.0], $arguments->queryEmbedding);
        $this->assertNull($arguments->queryText);
        $this->assertNull($arguments->matchThreshold);
        $this->assertNull($arguments->matchCount);
        $this->assertNull($arguments->column);
        $this->assertSame(Metric::Cosine, $arguments->metric);

        $arguments = MatchArguments::fromBody('match_documents', [
            'query_text' => 'cake', 'match_threshold' => 1, 'match_count' => 5, 'column' => 'embedding', 'metric' => 'inner_product',
        ]);

        $this->assertNull($arguments->queryEmbedding);
        $this->assertSame('cake', $arguments->queryText);
        $this->assertSame(1.0, $arguments->matchThreshold);
        $this->assertSame(5, $arguments->matchCount);
        $this->assertSame('embedding', $arguments->column);
        $this->assertSame(Metric::InnerProduct, $arguments->metric);
    }

    /**
     * @return iterable<string, array{array<int|string, mixed>, array<string, list<string>>}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'nothing to search' => [[], ['query_embedding' => ['query_embedding or query_text is required']]];
        yield 'empty vector' => [['query_embedding' => []], ['query_embedding' => ['expected a non-empty array of numbers']]];
        yield 'vector of strings' => [['query_embedding' => ['1', '2']], ['query_embedding' => ['invalid input syntax for type vector: every component must be a finite number']]];
        yield 'object instead of vector' => [['query_embedding' => ['x' => 1]], ['query_embedding' => ['expected a non-empty array of numbers']]];
        yield 'blank text' => [['query_text' => '  '], ['query_text' => ['expected a non-empty string']]];
        yield 'text longer than the cap' => [['query_text' => str_repeat('é', 8001)], ['query_text' => ['expected at most 8000 characters']]];
        yield 'vector and text together' => [['query_embedding' => [1, 2], 'query_text' => 'x'], ['query_text' => ['query_embedding and query_text are exclusive']]];
        yield 'bad count and threshold' => [['query_text' => 'x', 'match_count' => '5', 'match_threshold' => '0.5'], ['match_threshold' => ['expected a number'], 'match_count' => ['expected a positive integer']]];
        yield 'bad column and metric' => [['query_text' => 'x', 'column' => 'embedding; drop', 'metric' => 'cosine_distance'], ['column' => ['expected a column name'], 'metric' => ['expected one of cosine, l2, inner_product']]];
    }

    /**
     * @param  array<int|string, mixed>  $body
     * @param  array<string, list<string>>  $errors
     */
    #[DataProvider('invalidBodies')]
    public function test_invalid_arguments_are_reported_per_argument(array $body, array $errors): void
    {
        try {
            MatchArguments::fromBody('match_documents', $body);
            $this->fail('expected a RestException');
        } catch (RestException $exception) {
            $this->assertSame([
                'code' => '22023',
                'details' => json_encode($errors, JSON_UNESCAPED_UNICODE),
                'hint' => null,
                'message' => 'invalid arguments for function public.match_documents',
            ], $exception->toArray());
            $this->assertSame(400, $exception->status);
        }
    }

    public function test_the_query_text_cap_comes_from_the_configuration(): void
    {
        $this->assertSame(str_repeat('x', 8000), MatchArguments::fromBody('match_documents', ['query_text' => str_repeat('x', 8000)])->queryText);

        config(['rest.rpc.query_text_max_length' => 10]);

        try {
            MatchArguments::fromBody('match_documents', ['query_text' => str_repeat('x', 11)]);
            $this->fail('expected a RestException');
        } catch (RestException $exception) {
            $this->assertSame(json_encode(['query_text' => ['expected at most 10 characters']]), $exception->toArray()['details']);
        }

        $this->assertSame('short', MatchArguments::fromBody('match_documents', ['query_text' => 'short'])->queryText);
    }

    public function test_unknown_arguments_mean_no_such_function_like_postgrest(): void
    {
        try {
            MatchArguments::fromBody('match_documents', ['query_text' => 'x', 'limit' => 3]);
            $this->fail('expected a RestException');
        } catch (RestException $exception) {
            $this->assertSame(404, $exception->status);
            $this->assertSame('PGRST202', $exception->toArray()['code']);
            $this->assertStringContainsString('match_documents(query_text, limit)', $exception->toArray()['message']);
        }

        $this->expectException(RestException::class);
        MatchArguments::fromBody('match_documents', [[1, 2, 3]]);
    }
}
