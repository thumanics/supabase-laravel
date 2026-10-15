<?php

namespace App\Http\Controllers;

use App\Http\Requests\ModuleRequest;
use App\Http\Resources\Collections\ModuleCollection;
use App\Http\Resources\ModuleResource;
use App\Models\Module;
use App\Policies\ModulePolicy;
use App\Services\Modules\ModuleMenuSynchronizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Log;
use Orion\Http\Controllers\Controller;
use Orion\Http\Requests\Request;

/**
 * CRUD over the module DEFINITIONS.
 *
 * Reads are open to any authenticated account (ModulePolicy), writes to
 * administrators only — which is why this resource is registered in the
 * authenticated group rather than inside the `role:admin` sub-group.
 */
class ModuleController extends Controller
{
    protected $model = Module::class;

    protected $policy = ModulePolicy::class;

    protected $resource = ModuleResource::class;

    protected $collectionResource = ModuleCollection::class;

    protected $request = ModuleRequest::class;

    public function __construct(private readonly ModuleMenuSynchronizer $menuSynchronizer)
    {
        parent::__construct();
    }

    public function keyName(): string
    {
        return 'slug';
    }

    public function limit(): int
    {
        return config('app.limit_pagination');
    }

    public function maxLimit(): int
    {
        return config('app.max_pagination');
    }

    public function searchableBy(): array
    {
        return ['slug', 'label', 'is_enabled', 'menu_order', 'created_at'];
    }

    public function sortableBy(): array
    {
        return ['slug', 'label', 'is_enabled', 'menu_order', 'created_at'];
    }

    public function filterableBy(): array
    {
        return ['slug', 'label', 'is_enabled', 'menu_order', 'created_at'];
    }

    /**
     * The runtime manifest consumed by the Angular app: every module the caller
     * may open, in menu order, in camelCase.
     */
    public function manifest(HttpRequest $request): JsonResponse
    {
        $user = $request->user();

        $modules = Module::query()
            ->visibleTo($user)
            ->ordered()
            ->get();

        return response()->json([
            'data' => $modules->map(fn (Module $module) => $module->toManifestArray())->values()->all(),
            'meta' => [
                'total' => $modules->count(),
            ],
        ]);
    }

    protected function afterStore(Request $request, Model $entity)
    {
        $this->syncMenu($entity, 'store');

        return null;
    }

    protected function afterUpdate(Request $request, Model $entity)
    {
        $this->syncMenu($entity, 'update');

        return null;
    }

    protected function afterDestroy(Request $request, Model $entity)
    {
        $this->removeMenu($entity, 'destroy');

        return null;
    }

    protected function afterRestore(Request $request, Model $entity)
    {
        $this->syncMenu($entity, 'restore');

        return null;
    }

    /**
     * Menu synchronisation is a side effect: it must never turn a successful
     * write into a 500.
     */
    private function syncMenu(Model $entity, string $hook): void
    {
        try {
            if ($entity instanceof Module) {
                $this->menuSynchronizer->sync($entity);
            }
        } catch (\Throwable $exception) {
            Log::error("Module menu synchronisation failed on {$hook}", [
                'module' => $entity->getAttribute('slug'),
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    private function removeMenu(Model $entity, string $hook): void
    {
        try {
            if ($entity instanceof Module) {
                $this->menuSynchronizer->remove($entity);
            }
        } catch (\Throwable $exception) {
            Log::error("Module menu removal failed on {$hook}", [
                'module' => $entity->getAttribute('slug'),
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
