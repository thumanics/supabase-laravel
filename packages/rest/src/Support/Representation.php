<?php

namespace SupabaseLaravel\Rest\Support;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Orion\GatewayFactory;
use SupabaseLaravel\Rest\Query\SelectField;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;

/**
 * Rows as the API returns them: each model goes through the API resource of
 * its Orion controller (so hidden attributes stay hidden and computed ones
 * appear, exactly like /api), then `select=` keeps, renames and embeds.
 *
 * Embedded rows use the resource of the table registered for the related
 * model, or the model's own toArray() when that model is not exposed.
 */
class Representation
{
    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly GatewayFactory $gateways,
        private readonly SchemaInspector $schema,
    ) {}

    /**
     * @param  iterable<Model>  $entities
     * @param  list<SelectField>  $select
     * @param  class-string  $resourceClass
     * @param  array<string, Closure(Model): mixed>  $computed  columns added to every row (after the resource, before `select=`), e.g. the `similarity` of a match
     * @return list<array<string, mixed>>
     */
    public function rows(iterable $entities, array $select, string $resourceClass, Request $request, array $computed = []): array
    {
        $rows = [];
        foreach ($entities as $entity) {
            $row = $this->serialize($entity, $resourceClass, $request);
            foreach ($computed as $name => $value) {
                $row[$name] = $value($entity);
            }
            $rows[] = $this->project($entity, $row, $select, $request);
        }

        return $rows;
    }

    /**
     * @param  class-string  $resourceClass
     * @return array<string, mixed>
     */
    public function serialize(Model $entity, string $resourceClass, Request $request): array
    {
        $resolved = (new $resourceClass($entity))->resolve($request);

        return (array) json_decode((string) json_encode($resolved), true);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<SelectField>  $select
     * @return array<string, mixed>
     */
    private function project(Model $entity, array $row, array $select, Request $request): array
    {
        $output = [];
        foreach ($select as $field) {
            if ($field->isStar()) {
                $output = array_merge($output, $row);
            } elseif ($field->isEmbed()) {
                $output[$field->outputKey()] = $this->embed($entity, $field, $request);
            } elseif (array_key_exists($field->name, $row)) {
                $output[$field->outputKey()] = $row[$field->name];
            } elseif ($this->schema->hasColumn($entity, $field->name)) {
                throw RestException::columnNotAllowed($entity->getTable(), $field->name, 'select', 'The column is not part of the API resource of this table.');
            } else {
                throw RestException::columnNotFound($entity->getTable(), $field->name);
            }
        }

        return $output;
    }

    private function embed(Model $entity, SelectField $field, Request $request): mixed
    {
        // A property read would call any method of that name (Eloquent's
        // relation lookup): only a declared relation is followed.
        if ($entity->relationLoaded($field->relation())) {
            $related = $entity->getRelation($field->relation());
        } else {
            $relation = RelationResolver::resolve($entity, $field->relation())
                ?? throw RestException::relationshipNotFound($entity->getTable(), $field->relation());
            $related = $relation->getResults();
            $entity->setRelation($field->relation(), $related);
        }

        if ($related === null) {
            return null;
        }

        if ($related instanceof Collection) {
            return $related->map(fn (Model $model): array => $this->embeddedRow($model, $field, $request))->values()->all();
        }

        return $related instanceof Model ? $this->embeddedRow($related, $field, $request) : $related;
    }

    /**
     * @return array<string, mixed>
     */
    private function embeddedRow(Model $model, SelectField $field, Request $request): array
    {
        $definition = $this->registry->findByModel(get_class($model));
        $row = $definition !== null
            ? $this->serialize($model, $this->gateways->resourceClass($definition), $request)
            : $model->toArray();

        return $this->project($model, $row, $field->children ?? [], $request);
    }
}
