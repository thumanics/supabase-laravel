<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Embeddings;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use SupabaseLaravel\Vector\Contracts\EmbeddingProvider;
use SupabaseLaravel\Vector\Exceptions\EmbeddingException;

/**
 * Shared plumbing of the HTTP providers: one POST per batch, errors turned
 * into EmbeddingException, answer checked to be one finite vector per text.
 */
abstract class HttpEmbeddingProvider implements EmbeddingProvider
{
    public function __construct(
        protected readonly Http $http,
        protected readonly string $url,
        protected readonly string $model,
        protected readonly int $timeout = 60,
    ) {}

    abstract protected function driver(): string;

    abstract protected function endpoint(): string;

    /**
     * @param  list<string>  $texts
     * @return array<string, mixed>
     */
    abstract protected function body(array $texts): array;

    /**
     * The vectors of the response, in the order of the texts.
     *
     * @param  array<string, mixed>  $payload
     * @return list<mixed>|null null when the payload has not the expected shape
     */
    abstract protected function vectors(array $payload): ?array;

    protected function request(): PendingRequest
    {
        return $this->http->acceptJson()->asJson()->timeout($this->timeout);
    }

    /**
     * @param  list<string>  $texts
     * @return list<list<float>>
     */
    public function embed(array $texts): array
    {
        if ($texts === []) {
            return [];
        }

        try {
            $response = $this->request()->post($this->endpoint(), $this->body($texts));
        } catch (ConnectionException $exception) {
            throw EmbeddingException::provider($this->driver(), $exception->getMessage());
        }

        return $this->parse($response, count($texts));
    }

    /**
     * @return list<list<float>>
     */
    private function parse(Response $response, int $expected): array
    {
        if (! $response->successful()) {
            throw EmbeddingException::provider($this->driver(), 'HTTP '.$response->status().' '.substr($response->body(), 0, 200));
        }

        $payload = $response->json();
        $vectors = is_array($payload) ? $this->vectors($payload) : null;

        if ($vectors === null || count($vectors) !== $expected) {
            throw EmbeddingException::provider($this->driver(), "expected {$expected} embedding(s) in the answer");
        }

        $result = [];
        foreach ($vectors as $vector) {
            if (! is_array($vector) || $vector === []) {
                throw EmbeddingException::provider($this->driver(), 'an embedding is not a list of numbers');
            }
            $floats = [];
            foreach ($vector as $value) {
                if (! is_int($value) && ! is_float($value)) {
                    throw EmbeddingException::provider($this->driver(), 'an embedding is not a list of numbers');
                }
                $floats[] = (float) $value;
            }
            $result[] = $floats;
        }

        return $result;
    }
}
