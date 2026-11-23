<?php

declare(strict_types=1);

namespace App\Services\Studio\Ai;

/**
 * Ollama's chat endpoint, not streamed:
 * POST {url}/api/chat {"model", "messages": [...], "stream": false, "options": {"num_predict"}}
 *   -> {"message": {"role": "assistant", "content": "..."}}
 * https://github.com/ollama/ollama/blob/main/docs/api.md#generate-a-chat-completion
 */
final class OllamaChatProvider extends HttpChatProvider
{
    protected function endpoint(): string
    {
        return rtrim($this->url, '/').'/api/chat';
    }

    protected function body(string $system, string $user, int $maxTokens): array
    {
        return [
            'model' => $this->model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'stream' => false,
            'options' => ['num_predict' => $maxTokens, 'temperature' => 0.2],
        ];
    }

    protected function text(array $payload): ?string
    {
        $content = $payload['message']['content'] ?? null;

        return is_string($content) ? $content : null;
    }
}
