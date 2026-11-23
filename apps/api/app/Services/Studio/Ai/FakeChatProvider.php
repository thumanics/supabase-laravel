<?php

declare(strict_types=1);

namespace App\Services\Studio\Ai;

/**
 * The provider of the tests: answers what it was told to and keeps what it
 * was asked. Never selectable from the Studio (the setting only offers the
 * real drivers).
 */
final class FakeChatProvider implements ChatProvider
{
    public string $reply = "```sql\nselect 1\n```";

    /** @var list<array{system: string, user: string, max_tokens: int}> */
    public array $calls = [];

    public function complete(string $system, string $user, int $maxTokens): string
    {
        $this->calls[] = ['system' => $system, 'user' => $user, 'max_tokens' => $maxTokens];

        return $this->reply;
    }
}
