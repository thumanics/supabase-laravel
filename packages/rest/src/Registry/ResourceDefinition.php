<?php

namespace SupabaseLaravel\Rest\Registry;

use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionClass;
use SupabaseLaravel\Rest\Orion\ConfiguredResourceController;

/**
 * One table exposed under /rest/v1, as declared in `rest.resources`.
 */
final class ResourceDefinition
{
    /**
     * @param  class-string  $controller
     * @param  list<string>  $middleware
     * @param  array<string, mixed>  $options  options of a model+policy entry
     * @param  string|null  $schema  the schema `Accept-Profile` / `Content-Profile` must name to reach the table (one of `rest.schemas`); null: the default one
     */
    public function __construct(
        public readonly string $table,
        public readonly string $controller,
        public readonly bool $public = false,
        public readonly string $routeParameter = '',
        public readonly array $middleware = [],
        public readonly array $options = [],
        public readonly ?string $schema = null,
    ) {}

    /**
     * @param  class-string|array<string, mixed>  $entry
     */
    public static function fromConfig(string $table, string|array $entry): self
    {
        if (is_string($entry)) {
            $entry = ['controller' => $entry];
        }

        if (isset($entry['model'])) {
            $controller = ConfiguredResourceController::class;
        } elseif (isset($entry['controller'])) {
            $controller = $entry['controller'];
        } else {
            throw new InvalidArgumentException("rest.resources.{$table} needs a `controller` or a `model` (with its `policy`).");
        }

        return new self(
            table: $table,
            controller: $controller,
            public: (bool) ($entry['public'] ?? false),
            routeParameter: $entry['parameter'] ?? Str::singular(str_replace('-', '_', $table)),
            middleware: array_values($entry['middleware'] ?? []),
            options: $entry,
            schema: isset($entry['schema']) ? (string) $entry['schema'] : null,
        );
    }

    /**
     * The Eloquent model behind this table, read without building the
     * controller (Orion controllers declare it in `$model`).
     *
     * @return class-string|null
     */
    public function modelClass(): ?string
    {
        if (isset($this->options['model'])) {
            return $this->options['model'];
        }

        if (! class_exists($this->controller)) {
            return null;
        }

        return (new ReflectionClass($this->controller))->getDefaultProperties()['model'] ?? null;
    }
}
