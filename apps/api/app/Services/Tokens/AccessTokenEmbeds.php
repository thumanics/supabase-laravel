<?php

declare(strict_types=1);

namespace App\Services\Tokens;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Query\QueryStringParser;
use SupabaseLaravel\Rest\Query\SelectField;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use Throwable;

/**
 * Keeps a token restricted to tables inside its tables when the Data API
 * embeds relations (`select=*,author(*)`, `alias:author(posts(*))`, also on a
 * write answering `return=representation`): every embedded relation is
 * resolved to its table the way the REST package does (the relation name of
 * the Eloquent model, never the alias), through the nested levels. A `select`
 * that cannot be parsed or mapped is refused.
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

            if (! $model->isRelation($field->name)) {
                return false;
            }

            $related = $model->{$field->name}()->getRelated();
            $table = $this->registry->findByModel($related::class)->table ?? $related->getTable();

            if (! in_array($table, $allowed, true) || ! $this->within($related, $field->children ?? [], $allowed)) {
                return false;
            }
        }

        return true;
    }
}
