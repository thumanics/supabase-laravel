<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor;

use App\Services\Studio\DatabaseProbe;

/**
 * One thing the advisor noticed. `object` names it (the key of a dismissal,
 * with the rule), `params` feed the texts of the page (fr / en / pt, by rule
 * id), `fix` is SQL text to copy, never executed.
 */
final class Finding
{
    public const CRITICAL = 'critical';

    public const WARNING = 'warning';

    public const INFO = 'info';

    /**
     * @param  array<string, scalar|null>  $params
     */
    public function __construct(
        public readonly string $severity,
        public readonly string $object,
        public readonly array $params = [],
        public readonly ?string $fix = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(string $rule, string $category): array
    {
        $params = [];
        foreach ($this->params as $key => $value) {
            $params[$key] = is_string($value) ? DatabaseProbe::clean($value) : $value;
        }

        return [
            'rule' => $rule,
            'category' => $category,
            'severity' => $this->severity,
            'object' => DatabaseProbe::clean($this->object),
            'params' => $params,
            'fix' => DatabaseProbe::clean($this->fix),
        ];
    }
}
