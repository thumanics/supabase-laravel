<?php

declare(strict_types=1);

namespace App\Services\Studio\Ai;

use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Manager;
use InvalidArgumentException;

/**
 * Resolves the chat driver of `config('studio.ai')`: `openai`, `ollama`,
 * `fake` (tests), plus any driver added with extend(). The manager is itself
 * a provider: it delegates to the configured driver, built again for every
 * call because the settings change from the Studio without a restart.
 *
 * @method ChatProvider driver(?string $driver = null)
 */
class ChatManager extends Manager implements ChatProvider
{
    public const DRIVERS = ['openai', 'ollama'];

    public const OPENAI_URL = 'https://api.openai.com/v1';

    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('studio.ai.driver', '');
    }

    /**
     * A driver and a model are named, and the driver knows where to call:
     * a key or a base URL for openai, a base URL for ollama.
     */
    public function configured(): bool
    {
        $driver = $this->getDefaultDriver();
        $model = trim((string) $this->config->get('studio.ai.model', ''));
        $url = trim((string) $this->config->get('studio.ai.base_url', ''));
        $key = trim((string) $this->config->get('studio.ai.api_key', ''));

        return match (true) {
            $driver === 'fake' => true,
            $model === '' => false,
            $driver === 'openai' => $key !== '' || $url !== '',
            $driver === 'ollama' => $url !== '',
            default => isset($this->customCreators[$driver]),
        };
    }

    public function complete(string $system, string $user, int $maxTokens): string
    {
        $this->forgetDrivers();

        return $this->driver()->complete($system, $user, $maxTokens);
    }

    protected function createDriver($driver): ChatProvider
    {
        if (isset($this->customCreators[$driver])) {
            return $this->customCreators[$driver]($this->container);
        }

        $url = trim((string) $this->config->get('studio.ai.base_url', ''));
        $model = trim((string) $this->config->get('studio.ai.model', ''));
        $key = trim((string) $this->config->get('studio.ai.api_key', ''));
        $timeout = max(1, (int) $this->config->get('studio.ai.timeout', 60));
        $maxBytes = max(1024, (int) $this->config->get('studio.ai.max_response_bytes', 262144));

        return match ($driver) {
            'fake' => $this->container->make(FakeChatProvider::class),
            'ollama' => new OllamaChatProvider($this->container->make(Http::class), $this->container->make(AiEndpointGuard::class), $url, $model, $timeout, $maxBytes),
            'openai' => new OpenAiChatProvider($this->container->make(Http::class), $this->container->make(AiEndpointGuard::class), $url !== '' ? $url : self::OPENAI_URL, $model, $key !== '' ? $key : null, $timeout, $maxBytes),
            default => throw new InvalidArgumentException("Chat driver [{$driver}] is not supported."),
        };
    }
}
