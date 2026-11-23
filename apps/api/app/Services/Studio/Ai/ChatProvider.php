<?php

declare(strict_types=1);

namespace App\Services\Studio\Ai;

/**
 * A text generation provider of the Studio assistant: one system prompt,
 * one user message, one answer. The answer is untrusted text.
 */
interface ChatProvider
{
    /**
     * @throws AiException when the provider cannot be called or answers something unusable
     */
    public function complete(string $system, string $user, int $maxTokens): string;
}
