<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Embeddings;

/**
 * Ollama's batch embedding endpoint:
 * POST {url}/api/embed {"model": ..., "input": [...]} -> {"embeddings": [[...], ...]}
 * https://github.com/ollama/ollama/blob/main/docs/api.md#generate-embeddings
 */
final class OllamaEmbeddingProvider extends HttpEmbeddingProvider
{
    protected function driver(): string
    {
        return 'ollama';
    }

    protected function endpoint(): string
    {
        return rtrim($this->url, '/').'/api/embed';
    }

    protected function body(array $texts): array
    {
        return ['model' => $this->model, 'input' => $texts];
    }

    protected function vectors(array $payload): ?array
    {
        $embeddings = $payload['embeddings'] ?? null;

        return is_array($embeddings) && array_is_list($embeddings) ? $embeddings : null;
    }
}
