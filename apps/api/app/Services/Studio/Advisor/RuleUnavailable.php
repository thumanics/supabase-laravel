<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor;

use RuntimeException;

/**
 * A rule that cannot run here: `reason` is a short code, `hint` a one-line
 * way to make it run (shown as is, in English; the page has its own texts).
 */
final class RuleUnavailable extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly ?string $hint = null)
    {
        parent::__construct($reason);
    }
}
