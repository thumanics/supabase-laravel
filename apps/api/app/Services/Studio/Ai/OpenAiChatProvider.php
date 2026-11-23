<?php

declare(strict_types=1);

namespace App\Services\Studio\Ai;

use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;

/**
 * OpenAI Chat Completions API, also spoken by many servers (vLLM, LM Studio,
 * llama.cpp, LiteLLM, Mistral, Groq...):
 * POST {url}/chat/completions {"model", "messages": [...], "max_tokens"}
 *   -> {"choices": [{"message": {"content": "..."}}]}
 * https://platform.openai.com/docs/api-reference/chat
 */
final class OpenAiChatProvider extends HttpChatProvider
{
    public function __construct(
        Http $http,
        AiEndpointGuard $guard,
        string $url,
        string $model,
        private readonly ?string $key = null,
        int $timeout = 60,
        int $maxBytes = 262144,
    ) {
        parent::__construct($http, $guard, $url, $model, $timeout, $maxBytes);
    }

    protected function endpoint(): string
    {
        return rtrim($this->url, '/').'/chat/completions';
    }

    protected function authorize(PendingRequest $request): PendingRequest
    {
        return $this->key === null || $this->key === '' ? $request : $request->withToken($this->key);
    }

    protected function body(string $system, string $user, int $maxTokens): array
    {
        return [
            'model' => $this->model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'max_tokens' => $maxTokens,
            'temperature' => 0.2,
        ];
    }

    protected function text(array $payload): ?string
    {
        $content = $payload['choices'][0]['message']['content'] ?? null;

        return is_string($content) ? $content : null;
    }
}
