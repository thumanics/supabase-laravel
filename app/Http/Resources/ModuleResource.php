<?php

namespace App\Http\Resources;

use App\Models\Module;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Administration view of a module DEFINITION (the Orion `modules` resource).
 *
 * Columns stay snake_case here, like every other Orion resource of this API.
 * The runtime manifest (/api/modules-manifest) is the camelCase view and is
 * produced by App\Models\Module::toManifestArray().
 *
 * NOTE: every attribute is read from `$module`, never from `$this->...`. The
 * module has a column literally named `resource`, and JsonResource declares its
 * own `$resource` property (the wrapped model), so `$this->resource` would
 * silently serialise the whole model instead of the column.
 */
class ModuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray($request)
    {
        /** @var Module $module */
        $module = $this->resource;

        $data = [
            'id' => $module->id,
            'slug' => $module->slug,
            'label' => $module->label,
            'label_singular' => $module->label_singular,
            'description' => $module->description,
            'icon' => $module->icon,
            'color' => $module->color,
            'data_source' => $module->data_source,
            'resource' => $module->getAttribute('resource'),
            'fields' => $module->fieldDefinitions(),
            'actions' => array_merge((array) config('modules.default_actions', []), (array) ($module->actions ?? [])),
            'roles' => array_values((array) ($module->roles ?? [])),
            'category_id' => $module->category_id,
            'category' => $this->whenLoaded('category'),
            'menu_order' => $module->menu_order,
            'page_size' => $module->page_size,
            'is_enabled' => (bool) $module->is_enabled,
            'created_by' => $module->created_by,
            'route' => config('modules.menu_route_prefix', '/index/m/').$module->slug,
            'records_endpoint' => '/modules/'.$module->slug.'/records',
            'created_at' => $module->created_at,
            'updated_at' => $module->updated_at,
            'deleted_at' => $module->deleted_at,
        ];

        if ($request->isMethod('get') && $request->route('module')) {
            return [
                'message' => __('modules.show'),
                'data' => $data,
            ];
        }

        if ($request->isMethod('post') || $request->isMethod('put') || $request->isMethod('patch') || $request->isMethod('delete')) {
            if (strpos($request->getPathInfo(), 'search') === false) {
                return [
                    'message' => $this->successMessage($request),
                    'data' => $data,
                ];
            }
        }

        return $data;
    }

    private function successMessage($request): string
    {
        switch ($request->method()) {
            case 'POST':
                return __('modules.created');
            case 'PUT':
            case 'PATCH':
                return __('modules.updated');
            case 'DELETE':
                return __('modules.deleted');
            default:
                return __('modules.list');
        }
    }
}
