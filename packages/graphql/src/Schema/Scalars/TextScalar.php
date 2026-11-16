<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Schema\Scalars;

use GraphQL\Error\Error;
use GraphQL\Language\AST\FloatValueNode;
use GraphQL\Language\AST\IntValueNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\StringValueNode;
use GraphQL\Type\Definition\ScalarType;
use Stringable;

/**
 * A PostgreSQL value that travels as text (bigint, numeric, uuid, dates and
 * times): returned as a string so no precision is lost in a JSON number,
 * accepted as a string (or a number where `acceptsNumbers()` says so) and
 * checked against `pattern()`. PostgreSQL has the last word on the value.
 */
abstract class TextScalar extends ScalarType
{
    /**
     * Regular expression an input must match, null to accept any text.
     */
    protected function pattern(): ?string
    {
        return null;
    }

    protected function acceptsNumbers(): bool
    {
        return false;
    }

    public function serialize(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        throw new Error("{$this->name} cannot represent a value of type ".get_debug_type($value).'.');
    }

    public function parseValue(mixed $value): string
    {
        if (is_string($value) || ($this->acceptsNumbers() && (is_int($value) || is_float($value)))) {
            return $this->check((string) $value);
        }

        throw new Error("{$this->name} cannot represent a value of type ".get_debug_type($value).'.');
    }

    /**
     * @param  array<string, mixed>|null  $variables
     */
    public function parseLiteral(Node $valueNode, ?array $variables = null): string
    {
        if ($valueNode instanceof StringValueNode
            || ($this->acceptsNumbers() && ($valueNode instanceof IntValueNode || $valueNode instanceof FloatValueNode))) {
            return $this->check($valueNode->value);
        }

        throw new Error("{$this->name} cannot represent a {$valueNode->kind} literal.", $valueNode);
    }

    private function check(string $value): string
    {
        $pattern = $this->pattern();
        if ($pattern !== null && preg_match($pattern, $value) !== 1) {
            throw new Error("{$this->name} cannot represent the value \"{$value}\".");
        }

        return $value;
    }
}
