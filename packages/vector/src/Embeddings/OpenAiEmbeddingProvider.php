<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Embeddings;

use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;

/**
 * OpenAI embeddings API, also spoken by many local servers (vLLM, LM Studio,
 * llama.cpp, LiteLLM...):
 * POST {url}/embeddings {"model", "input": [...], "dimensions"?}
 *   -> {"data": [{"index": 0, "embedding": [...]}, ...]}
 * https://platform.openai.com/docs/api-reference/embeddings
 */
final class OpenAiEmbeddingProvider extends HttpEmbeddingProvider
{
    public function __construct(
        Http $http,
        string $url,
        string $model,
        private readonly ?string $key = null,
        private readonly ?int $dimensions = null,
        int $timeout = 60,
    ) {
        parent::__construct($http, $url, $model, $timeout);
    }

    protected function driver(): string
    {
        return 'openai';
    }

    protected function endpoint(): string
    {
        return rtrim($this->url, '/').'/embeddings';
    }

    protected function request(): PendingRequest
    {
        $request = parent::request();

        return $this->key === null || $this->key === '' ? $request : $request->withToken($this->key);
    }

    protected function body(array $texts): array
    {
        $body = ['model' => $this->model, 'input' => $texts, 'encoding_format' => 'float'];
        if ($this->dimensions !== null) {
            $body['dimensions'] = $this->dimensions;
        }

        return $body;
    }

    protected function vectors(array $payload): ?array
    {
        $data = $payload['data'] ?? null;
        if (! is_array($data) || ! array_is_list($data)) {
            return null;
        }

        $vectors = [];
        foreach ($data as $item) {
            if (! is_array($item) || ! array_key_exists('embedding', $item)) {
                return null;
            }
            $vectors[(int) ($item['index'] ?? count($vectors))] = $item['embedding'];
        }
        ksort($vectors);

        return array_values($vectors);
    }
}
