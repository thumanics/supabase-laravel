<?php

declare(strict_types=1);

namespace App\Services\Tokens;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Query\QueryStringParser;
use SupabaseLaravel\Rest\Query\SelectField;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Rest\Support\RelationResolver;
use Throwable;

/**
 * Keeps a token restricted to tables inside its tables when the Data API
 * embeds relations (`select=*,author(*)`, `alias:author(posts(*))`, also on a
 * write answering `return=representation`): every embedded relation is
 * resolved to its table the way the REST package does (the relation name of
 * the Eloquent model, never the alias), through the nested levels. A `select`
 * that cannot be parsed or mapped is refused.
 *
 * The names come from the query string and this check runs BEFORE the Data
 * API opens its transaction: a name is only followed when the model
 * declares it as a relation (RelationResolver, the rule of the REST
 * package). `select=save(id)` never calls `save()`: any other method of the
 * model is an unknown relation, hence a refusal. The includes whitelist of
 * the resource is the Data API's to apply, with its own error, afterwards.
 */
class AccessTokenEmbeds
{
    public function __construct(
        private readonly QueryStringParser $parser,
        private readonly ResourceRegistry $registry,
    ) {}

    /**
     * @param  list<string>  $allowed  the tables of the token
     */
    public function staysWithin(Request $request, string $table, array $allowed): bool
    {
        $select = null;

        foreach ($this->parser->pairs((string) $request->server->get('QUERY_STRING', '')) as [$key, $value]) {
            if ($key === 'select') {
                $select = $value;
            }
        }

        if ($select === null || ! str_contains($select, '(')) {
            return ! str_contains((string) $select, '!');
        }

        $definition = $this->registry->find($table);
        $class = $definition?->modelClass();
        if ($class === null || ! class_exists($class)) {
            return false;
        }

        try {
            $fields = $this->parser->parseSelect($select);
            $model = new $class;

            return $model instanceof Model && $this->within($model, $fields, $allowed);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<SelectField>  $fields
     * @param  list<string>  $allowed
     */
    private function within(Model $model, array $fields, array $allowed): bool
    {
        foreach ($fields as $field) {
            if (! $field->isEmbed()) {
                continue;
            }

            // The relation the REST layer will follow: the hint of `name!hint` when
            // there is one, so the tables checked here are the ones really read.
            $relation = $field->relation();

            $resolved = RelationResolver::resolve($model, $relation);

            if ($resolved === null) {
                return false;
            }

            $related = $resolved->getRelated();
            $table = $this->registry->findByModel($related::class)->table ?? $related->getTable();

            if (! in_array($table, $allowed, true) || ! $this->within($related, $field->children ?? [], $allowed)) {
                return false;
            }
        }

        return true;
    }
}
