<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

/**
 * POST /api/chat/messages/{message}/reactions {emoji}
 *
 * An emoji and nothing else: symbols, their joiners and modifiers, keycaps.
 * Letters, markup and blank space are refused.
 */
class ReactionRequest extends ChatRequest
{
    public const EMOJI_PATTERN = '/^(?:[\p{So}\p{Sk}\x{200D}\x{FE0F}\x{20E3}\x{E0020}-\x{E007F}]|[#*0-9]\x{FE0F}?\x{20E3}|[\x{1F1E6}-\x{1F1FF}]){1,16}$/u';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['emoji' => ['required', 'string', 'max:32', 'regex:'.self::EMOJI_PATTERN]];
    }

    public function emoji(): string
    {
        return (string) $this->validated('emoji');
    }
}
