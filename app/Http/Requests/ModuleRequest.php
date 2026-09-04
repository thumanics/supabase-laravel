<?php

namespace App\Http\Requests;

use App\Services\Modules\ModuleSchemaValidator;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Orion\Http\Requests\Request;

/**
 * Validation of a module DEFINITION. The `fields` contract is delegated to
 * App\Services\Modules\ModuleSchemaValidator so it stays unit-testable and so
 * the exact same rules apply wherever a definition is written.
 */
class ModuleRequest extends Request
{
    /**
     * The composer UI is camelCase; the columns are snake_case. Accept both.
     *
     * @var array<string, string>
     */
    private const ALIASES = [
        'labelSingular' => 'label_singular',
        'dataSource' => 'data_source',
        'categoryId' => 'category_id',
        'menuOrder' => 'menu_order',
        'pageSize' => 'page_size',
        'isEnabled' => 'is_enabled',
    ];

    protected function prepareForValidation(): void
    {
        $merge = [];

        foreach (self::ALIASES as $camel => $snake) {
            if ($this->has($camel) && ! $this->has($snake)) {
                $merge[$snake] = $this->input($camel);
            }
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    public function storeRules(): array
    {
        return [
            'slug' => ['nullable', 'string', 'max:120', 'regex:'.$this->slugPattern(), 'unique:modules,slug'],
            'label' => ['required', 'string', 'max:120'],
            'label_singular' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon' => ['nullable', 'string', 'max:60'],
            'color' => ['nullable', 'string', 'regex:'.$this->colorPattern()],
            'data_source' => ['nullable', Rule::in((array) config('modules.data_sources', []))],
            'resource' => ['nullable', 'string', Rule::in((array) config('modules.resources', []))],
            'fields' => ['required', 'array'],
            'actions' => ['nullable', 'array'],
            'roles' => ['nullable', 'array'],
            'roles.*' => ['string', 'max:120'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'menu_order' => ['nullable', 'integer', 'min:0'],
            'page_size' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('modules.max_page_size', 100)],
            'is_enabled' => ['nullable', 'boolean'],
        ] + $this->actionRules();
    }

    public function updateRules(): array
    {
        $moduleKey = $this->route('module');

        return [
            'slug' => [
                'sometimes',
                'required',
                'string',
                'max:120',
                'regex:'.$this->slugPattern(),
                Rule::unique('modules', 'slug')->ignore($moduleKey, 'slug'),
            ],
            'label' => ['sometimes', 'required', 'string', 'max:120'],
            'label_singular' => ['sometimes', 'nullable', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:60'],
            'color' => ['sometimes', 'nullable', 'string', 'regex:'.$this->colorPattern()],
            'data_source' => ['sometimes', 'nullable', Rule::in((array) config('modules.data_sources', []))],
            'resource' => ['sometimes', 'nullable', 'string', Rule::in((array) config('modules.resources', []))],
            'fields' => ['sometimes', 'required', 'array'],
            'actions' => ['sometimes', 'nullable', 'array'],
            'roles' => ['sometimes', 'nullable', 'array'],
            'roles.*' => ['string', 'max:120'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
            'menu_order' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'page_size' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.(int) config('modules.max_page_size', 100)],
            'is_enabled' => ['sometimes', 'nullable', 'boolean'],
        ] + $this->actionRules();
    }

    public function withValidator(ValidatorContract $validator): void
    {
        $validator->after(function (ValidatorContract $validator): void {
            $this->validateSchema($validator);
            $this->validateDataSource($validator);
            $this->validateSlugIsNotReserved($validator);
        });
    }

    /**
     * Some slugs are owned by the shared Angular table (which special-cases
     * them to choose an action menu) or would shadow an existing /api path.
     * The check runs on the EFFECTIVE slug, i.e. the one derived from `label`
     * when the administrator did not supply one.
     */
    private function validateSlugIsNotReserved(ValidatorContract $validator): void
    {
        if ($validator->errors()->has('slug')) {
            return;
        }

        $slug = $this->input('slug');

        if (blank($slug)) {
            if (! $this->has('label')) {
                return;
            }

            $slug = Str::slug((string) $this->input('label'));
        }

        if (in_array($slug, (array) config('modules.reserved_slugs', []), true)) {
            $validator->errors()->add(
                'slug',
                "The slug \"{$slug}\" is reserved by the application and cannot be used for a module."
            );
        }
    }

    /**
     * Delegate the field contract to the dedicated service and re-key its
     * messages onto this request's error bag.
     */
    private function validateSchema(ValidatorContract $validator): void
    {
        if (! $this->has('fields')) {
            return;
        }

        // Do not pile schema errors on top of a `fields` type error.
        if ($validator->errors()->has('fields')) {
            return;
        }

        try {
            app(ModuleSchemaValidator::class)->validate($this->input('fields'));
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $path => $messages) {
                foreach ((array) $messages as $message) {
                    $validator->errors()->add($path, $message);
                }
            }
        }
    }

    /**
     * `resource` is required (and only meaningful) when the module is a UI over
     * an existing endpoint.
     */
    private function validateDataSource(ValidatorContract $validator): void
    {
        if (! $this->has('data_source')) {
            return;
        }

        $dataSource = $this->input('data_source');
        $resource = $this->input('resource');

        if ($dataSource === 'resource' && blank($resource)) {
            $validator->errors()->add('resource', 'A resource-backed module must name the API resource it exposes.');
        }

        if ($dataSource === 'managed' && filled($resource)) {
            $validator->errors()->add('resource', 'A managed module stores its own records and must not name an API resource.');
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function actionRules(): array
    {
        $rules = [];

        foreach (array_keys((array) config('modules.default_actions', [])) as $action) {
            $rules['actions.'.$action] = ['sometimes', 'boolean'];
        }

        return $rules;
    }

    private function slugPattern(): string
    {
        return '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
    }

    private function colorPattern(): string
    {
        return '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/';
    }
}
