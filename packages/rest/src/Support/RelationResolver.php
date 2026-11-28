<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * The Eloquent relation a name of the query string (`select=name(...)`,
 * `name!hint(...)`) designates, or null.
 *
 * A name coming from a request is never called as a method unless that
 * method DECLARES a relation: public, not static, without required
 * argument, with a return type that is a subclass of Relation.
 * `Model::isRelation()` only says that a method of that name exists, and
 * `save`, `touch`, `push`, `delete`... exist on every model.
 */
final class RelationResolver
{
    /** @var array<string, bool> */
    private static array $declared = [];

    /**
     * @return Relation<*, *, *>|null
     */
    public static function resolve(Model $model, string $name): ?Relation
    {
        if (! self::declaresRelation($model, $name)) {
            return null;
        }

        $relation = $model->{$name}();

        return $relation instanceof Relation ? $relation : null;
    }

    public static function declaresRelation(Model $model, string $name): bool
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            return false;
        }

        return self::$declared[$model::class.'::'.strtolower($name)] ??= self::inspect($model, $name);
    }

    private static function inspect(Model $model, string $name): bool
    {
        if (! method_exists($model, $name)) {
            return false;
        }

        $method = new ReflectionMethod($model, $name);
        $type = $method->getReturnType();

        return $method->isPublic()
            && ! $method->isStatic()
            && ! $method->isAbstract()
            && $method->getNumberOfRequiredParameters() === 0
            && $type instanceof ReflectionNamedType
            && ! $type->isBuiltin()
            && is_a($type->getName(), Relation::class, true);
    }
}
