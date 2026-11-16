<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Schema\Scalars;

use GraphQL\Language\AST\Node;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Utils\AST;

/**
 * Any JSON value (json, jsonb and the types that have no GraphQL
 * counterpart), passed through as it is.
 */
class Json extends ScalarType
{
    public string $name = 'JSON';

    public ?string $description = 'Any JSON value (json, jsonb).';

    public function serialize(mixed $value): mixed
    {
        return $value;
    }

    public function parseValue(mixed $value): mixed
    {
        return $value;
    }

    /**
     * @param  array<string, mixed>|null  $variables
     */
    public function parseLiteral(Node $valueNode, ?array $variables = null): mixed
    {
        return AST::valueFromASTUntyped($valueNode, $variables);
    }
}
