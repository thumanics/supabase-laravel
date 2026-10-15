<?php

namespace SupabaseLaravel\Rest\Orion;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Orion\Http\Controllers\BaseController;
use SupabaseLaravel\Rest\Registry\ResourceDefinition;

/**
 * Builds a fresh Orion controller (Orion controllers keep per-request state)
 * wrapped in a gateway for one exposed table.
 */
class GatewayFactory
{
    /** @var array<string, class-string> */
    private array $resourceClasses = [];

    public function __construct(private readonly Container $container) {}

    public function make(ResourceDefinition $definition): OrionGateway
    {
        $controller = $definition->controller === ConfiguredResourceController::class
            ? $this->container->makeWith(ConfiguredResourceController::class, ['definition' => $definition->options])
            : $this->container->make($definition->controller);

        if (! $controller instanceof BaseController) {
            throw new InvalidArgumentException("rest.resources.{$definition->table}: {$definition->controller} is not an Orion controller.");
        }

        return new OrionGateway($controller, $definition);
    }

    /**
     * The API resource class of a registered table (cached by table).
     *
     * @return class-string
     */
    public function resourceClass(ResourceDefinition $definition): string
    {
        return $this->resourceClasses[$definition->table] ??= $this->make($definition)->resourceClass();
    }
}
