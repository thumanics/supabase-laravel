<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Embeddings;

use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Manager;
use InvalidArgumentException;
use SupabaseLaravel\Vector\Contracts\EmbeddingProvider;

/**
 * Resolves the embedding drivers of `config('vector.drivers')`: `fake`,
 * `ollama`, `openai`, plus any driver added with extend(). The manager is
 * itself a provider: it delegates to the default driver.
 *
 * @method EmbeddingProvider driver(?string $driver = null)
 */
class EmbeddingManager extends Manager implements EmbeddingProvider
{
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('vector.default', 'fake');
    }

    /**
     * @param  list<string>  $texts
     * @return list<list<float>>
     */
    public function embed(array $texts): array
    {
        return $this->driver()->embed($texts);
    }

    /**
     * Drivers are named by the keys of `vector.drivers` and built from the
     * `driver` of their entry, so `openai_small` and `openai_large` can
     * both use the openai driver.
     */
    protected function createDriver($driver): EmbeddingProvider
    {
        $options = $this->options($driver);
        $type = (string) ($options['driver'] ?? $driver);

        if (isset($this->customCreators[$type])) {
            return $this->customCreators[$type]($this->container, $options);
        }

        return match ($type) {
            'fake' => new FakeEmbeddingProvider(max(1, (int) ($options['dimensions'] ?? 64))),
            'ollama' => new OllamaEmbeddingProvider(
                $this->container->make(Http::class),
                (string) ($options['url'] ?? 'http://127.0.0.1:11434'),
                (string) ($options['model'] ?? 'nomic-embed-text'),
                max(1, (int) ($options['timeout'] ?? 60)),
            ),
            'openai' => new OpenAiEmbeddingProvider(
                $this->container->make(Http::class),
                (string) ($options['url'] ?? 'https://api.openai.com/v1'),
                (string) ($options['model'] ?? 'text-embedding-3-small'),
                isset($options['key']) ? (string) $options['key'] : null,
                isset($options['dimensions']) && $options['dimensions'] !== '' ? (int) $options['dimensions'] : null,
                max(1, (int) ($options['timeout'] ?? 60)),
            ),
            default => throw new InvalidArgumentException("Embedding driver [{$driver}] is not supported."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function options(string $driver): array
    {
        $options = $this->config->get("vector.drivers.{$driver}");

        if (! is_array($options)) {
            throw new InvalidArgumentException("Embedding driver [{$driver}] is not configured in vector.drivers.");
        }

        return $options;
    }
}
