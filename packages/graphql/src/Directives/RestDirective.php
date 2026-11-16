<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Directives;

use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Container\Container;
use Nuwave\Lighthouse\Schema\Directives\BaseDirective;
use Nuwave\Lighthouse\Schema\Values\FieldValue;
use Nuwave\Lighthouse\Support\Contracts\ComplexityResolverDirective;
use Nuwave\Lighthouse\Support\Contracts\FieldResolver as FieldResolverDirective;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use SupabaseLaravel\GraphQL\Execution\FieldResolver;

/**
 * `@rest`: the field is resolved by the Data API. Written by
 * SchemaGenerator on every generated field that reaches a table; the
 * arguments carry what the resolver needs, so that a cached schema is
 * served without reading the database catalogue again.
 */
class RestDirective extends BaseDirective implements ComplexityResolverDirective, FieldResolverDirective
{
    public static function definition(): string
    {
        return /** @lang GraphQL */ <<<'GRAPHQL'
"""
Resolve the field through the Data API (/rest/v1) services.
"""
directive @rest(
  """
  collection, find, insert, update, delete, one, many, list or nothing.
  """
  action: String!

  """
  Exposed table (key of `rest.resources`) the field reads or writes.
  """
  table: String

  """
  Column of `table`: the primary key (find) or the join column (one, many).
  """
  column: String

  """
  Column of the parent row whose value `column` must equal (one, many).
  """
  references: String
) on FIELD_DEFINITION
GRAPHQL;
    }

    public function resolveField(FieldValue $fieldValue): callable
    {
        $field = [
            'action' => (string) $this->directiveArgValue('action'),
            'table' => $this->optionalArgument('table'),
            'column' => $this->optionalArgument('column'),
            'references' => $this->optionalArgument('references'),
        ];

        return static fn (mixed $root, array $args, GraphQLContext $context, ResolveInfo $resolveInfo): mixed => Container::getInstance()
            ->make(FieldResolver::class)
            ->resolve($field, $root, $args, $context, $resolveInfo);
    }

    /**
     * A collection costs its selection once per row of the page; any other
     * field its selection plus one.
     */
    public function complexityResolver(FieldValue $fieldValue): callable
    {
        $paginated = in_array($this->directiveArgValue('action'), ['collection', 'many'], true);

        return static fn (int $childrenComplexity, array $args): int => 1 + $childrenComplexity * ($paginated ? max(1, FieldResolver::pageSize($args)) : 1);
    }

    private function optionalArgument(string $name): ?string
    {
        $value = $this->directiveArgValue($name);

        return is_string($value) ? $value : null;
    }
}
