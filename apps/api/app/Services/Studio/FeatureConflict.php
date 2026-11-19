<?php

declare(strict_types=1);

namespace App\Services\Studio;

use RuntimeException;

/**
 * A brick cannot be switched because of the bricks it is tied to: those that
 * still need it (turning off) or that it needs (turning on).
 */
class FeatureConflict extends RuntimeException
{
    public const DEPENDENTS = 'feature_has_dependents';

    public const REQUIRES = 'feature_requires_disabled';

    /**
     * @param  list<string>  $related
     */
    public function __construct(public readonly string $reason, public readonly array $related)
    {
        parent::__construct($reason);
    }
}
