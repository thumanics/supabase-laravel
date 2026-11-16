<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Execution;

use Closure;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Http\Request;
use LogicException;
use Nuwave\Lighthouse\Execution\BatchLoader\BatchLoaderRegistry;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use SupabaseLaravel\GraphQL\Exceptions\GraphQLError;
use SupabaseLaravel\GraphQL\Http\Middleware\AtomicMutations;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Query\Condition;
use Throwable;

/**
 * Resolvers of the generated fields, one per `action` of the `@rest`
 * directive. They only translate GraphQL arguments and shape results:
 * every read and write goes through TableExecutor.
 */
class FieldResolver
{
    public function __construct(
        private readonly TableExecutor $executor,
        private readonly QueryFactory $queries,
    ) {}

    /**
     * @param  array{action: string, table: ?string, column: ?string, references: ?string}  $field  arguments of `@rest`
     * @param  array<string, mixed>  $args
     */
    public function resolve(array $field, mixed $root, array $args, GraphQLContext $context, ResolveInfo $info): mixed
    {
        $table = (string) $field['table'];
        $column = (string) $field['column'];
        $references = (string) $field['references'];

        return match ($field['action']) {
            'collection' => $this->collection($table, $args, self::request($context), $info),
            'find' => $this->find($table, $column, $args, self::request($context)),
            'insert' => $this->insert($table, $args, self::request($context)),
            'update' => $this->update($table, $args, self::request($context)),
            'delete' => $this->delete($table, $args, self::request($context)),
            'one' => $this->one($table, $column, $references, $root, self::request($context), $info),
            'many' => $this->many($table, $column, $references, $root, $args, self::request($context), $info),
            'list' => self::listValue($root instanceof Row ? $root[$info->fieldName] : null),
            'nothing' => null,
            default => throw new LogicException("Unknown @rest action [{$field['action']}]."),
        };
    }

    /**
     * Rows a collection field returns: `first`, or the default page size,
     * never more than `graphql.max_page_size`.
     *
     * @param  array<string, mixed>  $args
     */
    public static function pageSize(array $args): int
    {
        $first = $args['first'] ?? null;
        $max = max(1, (int) config('graphql.max_page_size', 100));

        return is_int($first)
            ? min(max(0, $first), $max)
            : min(max(1, (int) config('graphql.default_page_size', 30)), $max);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function collection(string $table, array $args, Request $request, ResolveInfo $info): array
    {
        [$limit, $offset] = self::window($args);
        $selection = $info->getFieldSelection();

        return $this->executor->read(
            $request,
            $table,
            $this->queries->make($args['filter'] ?? null, $args['orderBy'] ?? [], $limit, $offset),
            count: isset($selection['totalCount']),
            probe: isset($selection['pageInfo']),
        )->toConnection();
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function find(string $table, string $column, array $args, Request $request): ?Row
    {
        $key = $args[$column] ?? null;
        if (! is_scalar($key)) {
            return null;
        }

        $query = $this->queries->make(limit: 1, conditions: [new Condition($column, 'eq', (string) $key)]);

        return $this->executor->read($request, $table, $query)->rows[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{affectedCount: int, records: list<Row>}
     */
    private function insert(string $table, array $args, Request $request): array
    {
        return $this->mutate($request, fn (): array => $this->executor->insert(
            $request,
            $table,
            $this->queries->make(),
            array_values((array) ($args['objects'] ?? [])),
        ));
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{affectedCount: int, records: list<Row>}
     */
    private function update(string $table, array $args, Request $request): array
    {
        return $this->mutate($request, fn (): array => $this->executor->update(
            $request,
            $table,
            $this->queries->make($args['filter'] ?? null),
            (array) ($args['set'] ?? []),
            (int) ($args['atMost'] ?? 1),
        ));
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{affectedCount: int, records: list<Row>}
     */
    private function delete(string $table, array $args, Request $request): array
    {
        return $this->mutate($request, fn (): array => $this->executor->delete(
            $request,
            $table,
            $this->queries->make($args['filter'] ?? null),
            (int) ($args['atMost'] ?? 1),
        ));
    }

    /**
     * The row `$table.$column` = the parent's `$references` (foreign key followed forwards).
     */
    private function one(string $table, string $column, string $references, mixed $root, Request $request, ResolveInfo $info): mixed
    {
        $key = $root instanceof Row ? $root->model->getAttribute($references) : null;
        if (! is_int($key) && ! is_string($key)) {
            return null;
        }

        return $this->loader($table, $column, [], $request, $info)->one($key);
    }

    /**
     * The rows whose `$table.$column` = the parent's `$references` (foreign key followed backwards).
     *
     * @param  array<string, mixed>  $args
     */
    private function many(string $table, string $column, string $references, mixed $root, array $args, Request $request, ResolveInfo $info): mixed
    {
        [$limit, $offset] = self::window($args);
        $key = $root instanceof Row ? $root->model->getAttribute($references) : null;
        if (! is_int($key) && ! is_string($key)) {
            return (new Page([], $offset, 0, false))->toConnection();
        }

        return $this->loader($table, $column, $args, $request, $info)->many($key, $limit, $offset);
    }

    /**
     * One loader per field of the query (whatever the parent row), so that
     * all the parents share a single read.
     *
     * @param  array<string, mixed>  $args
     */
    private function loader(string $table, string $column, array $args, Request $request, ResolveInfo $info): RelationLoader
    {
        return BatchLoaderRegistry::instance($info->path, fn (): RelationLoader => new RelationLoader(
            $this->executor,
            $this->queries,
            $request,
            $table,
            $column,
            $args['filter'] ?? null,
            $args['orderBy'] ?? [],
            max(1, (int) config('graphql.max_related_rows', 1000)),
        ));
    }

    /**
     * Runs a write. After a failed one the whole request is rolled back
     * (AtomicMutations), so the mutations that follow are not attempted.
     *
     * @param  Closure(): list<Row>  $write
     * @return array{affectedCount: int, records: list<Row>}
     */
    private function mutate(Request $request, Closure $write): array
    {
        if ($request->attributes->get(AtomicMutations::FAILED) === true) {
            throw new GraphQLError(new RestException(
                400,
                '25P02',
                'current transaction is aborted, commands ignored until end of transaction block',
                'A previous mutation of this request failed: every write of the request is rolled back.',
            ));
        }

        try {
            $rows = $write();
        } catch (Throwable $exception) {
            $request->attributes->set(AtomicMutations::FAILED, true);

            throw $exception;
        }

        return ['affectedCount' => count($rows), 'records' => $rows];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{0: int, 1: int} limit and offset
     */
    private static function window(array $args): array
    {
        $first = $args['first'] ?? null;
        $offset = $args['offset'] ?? 0;
        if ((is_int($first) && $first < 0) || ! is_int($offset) || $offset < 0) {
            throw new GraphQLError(RestException::parse('`first` and `offset` must not be negative.'));
        }

        return [self::pageSize($args), $offset];
    }

    /**
     * An array column the model does not cast arrives as PostgreSQL's text
     * form (`{a,"b c",NULL}`): one-dimensional literals are split, anything
     * else is returned as it is.
     */
    private static function listValue(mixed $value): mixed
    {
        if (! is_string($value) || ! str_starts_with($value, '{') || ! str_ends_with($value, '}')) {
            return $value;
        }

        $items = [];
        $item = '';
        $quoted = false;
        $inQuotes = false;
        $length = strlen($value) - 1;

        for ($index = 1; $index <= $length; $index++) {
            $character = $value[$index];

            if ($inQuotes) {
                if ($character === '\\' && $index + 1 < $length) {
                    $item .= $value[++$index];
                } elseif ($character === '"') {
                    $inQuotes = false;
                } else {
                    $item .= $character;
                }
            } elseif ($character === '"') {
                $inQuotes = $quoted = true;
            } elseif ($character === '{') {
                // Nested arrays keep PostgreSQL's text form.
                return $value;
            } elseif ($character === ',' || $index === $length) {
                if ($quoted || $item !== '' || $character === ',') {
                    $items[] = ! $quoted && strcasecmp($item, 'NULL') === 0 ? null : $item;
                }
                $item = '';
                $quoted = false;
            } else {
                $item .= $character;
            }
        }

        return $items;
    }

    private static function request(GraphQLContext $context): Request
    {
        return $context->request() ?? throw new LogicException('The generated GraphQL schema is only served over HTTP.');
    }
}
