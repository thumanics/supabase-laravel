<?php

namespace App\Models;

use App\Services\Modules\ModuleSchemaValidator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A runtime, database-driven CRUD module.
 *
 * The administrator composes the definition in the UI, it is stored here, and
 * the Angular app renders it at runtime. Nothing is generated on disk and no
 * DDL is executed: rows of a `managed` module live in `module_records.data`.
 *
 * NOTE: HasSlug is deliberately NOT used. The slug is part of the public API
 * contract (`/api/modules/{slug}/records`) so the administrator supplies it and
 * it is validated; it is only derived from `label` when omitted.
 */
class Module extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'slug',
        'label',
        'label_singular',
        'description',
        'icon',
        'color',
        'data_source',
        'resource',
        'fields',
        'actions',
        'roles',
        'category_id',
        'menu_order',
        'page_size',
        'is_enabled',
        'created_by',
    ];

    protected $attributes = [
        'icon' => 'widgets',
        'color' => '#4f46e5',
        'data_source' => 'managed',
        'fields' => '[]',
        'actions' => '{}',
        'roles' => '[]',
        'menu_order' => 0,
        'page_size' => 10,
        'is_enabled' => true,
    ];

    /**
     * `fields`, `actions` and `roles` are jsonb columns (see
     * 2026_10_16_090000_convert_module_json_columns_to_jsonb).
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fields' => 'array',
            'actions' => 'array',
            'roles' => 'array',
            'is_enabled' => 'boolean',
            'menu_order' => 'integer',
            'page_size' => 'integer',
            'category_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $module): void {
            if (blank($module->slug) && filled($module->label)) {
                $module->slug = Str::slug($module->label);
            }

            if (blank($module->label_singular) && filled($module->label)) {
                $module->label_singular = $module->label;
            }

            // Persist the CANONICAL definition, so the runtime always receives
            // every key of the contract (options, min/max, helpText, ...) even
            // when the composer omitted the optional ones. The payload has
            // already been validated by ModuleRequest; if it somehow has not,
            // keep the raw value rather than silently rewriting it.
            if ($module->isDirty('fields')) {
                try {
                    $module->fields = app(ModuleSchemaValidator::class)->validate($module->fields);
                } catch (ValidationException) {
                    // left as supplied on purpose — see above
                }
            }
        });

        static::creating(function (self $module): void {
            if ($module->created_by === null && Auth::check()) {
                $module->created_by = Auth::id();
            }
        });
    }

    public function records(): HasMany
    {
        return $this->hasMany(ModuleRecord::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('is_enabled', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('menu_order')->orderBy('label');
    }

    /**
     * Modules a given account may open: enabled, and either open to every
     * authenticated role (empty `roles`) or explicitly listing one of theirs.
     *
     * Each role is matched with the jsonb containment `roles @> '["role"]'`.
     */
    public function scopeVisibleTo(Builder $query, $user): Builder
    {
        $roles = $this->roleNamesOf($user);

        return $query->enabled()->where(function (Builder $inner) use ($roles) {
            $inner->whereJsonLength('roles', 0);

            foreach ($roles as $role) {
                $inner->orWhereJsonContains('roles', [$role]);
            }
        });
    }

    /**
     * Role check used by the record endpoints. Administrators bypass it, but
     * never the disabled-module check (that one is handled by the controller).
     */
    public function isVisibleTo($user): bool
    {
        if ($user === null) {
            return false;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('admin')) {
            return true;
        }

        $allowed = array_values(array_filter((array) ($this->roles ?? [])));

        if ($allowed === []) {
            return true;
        }

        return array_intersect($allowed, $this->roleNamesOf($user)) !== [];
    }

    /**
     * Whether the definition allows a given write. Unknown actions default to
     * the config defaults, so an older definition keeps working.
     */
    public function allowsAction(string $action): bool
    {
        $defaults = (array) config('modules.default_actions', []);
        $actions = (array) ($this->actions ?? []);

        if (array_key_exists($action, $actions)) {
            return filter_var($actions[$action], FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) ($defaults[$action] ?? false);
    }

    /**
     * @return array<int, array<string, mixed>> the field definitions, ordered
     */
    public function fieldDefinitions(): array
    {
        $fields = array_values(array_filter((array) ($this->fields ?? []), 'is_array'));

        usort($fields, static fn ($a, $b) => ((int) ($a['order'] ?? 0)) <=> ((int) ($b['order'] ?? 0)));

        return $fields;
    }

    /**
     * @return array<string, array<string, mixed>> field definitions keyed by their `key`
     */
    public function fieldMap(): array
    {
        $map = [];

        foreach ($this->fieldDefinitions() as $field) {
            if (isset($field['key']) && is_string($field['key'])) {
                $map[$field['key']] = $field;
            }
        }

        return $map;
    }

    /**
     * @return array<int, string> the keys declared by the schema (the ONLY keys
     *                            that may ever be filtered or sorted on)
     */
    public function fieldKeys(): array
    {
        return array_keys($this->fieldMap());
    }

    public function isManaged(): bool
    {
        return $this->data_source !== 'resource';
    }

    /**
     * camelCase definition consumed by the Angular runtime (`/api/modules-manifest`).
     *
     * @return array<string, mixed>
     */
    public function toManifestArray(): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'label' => $this->label,
            'labelSingular' => $this->label_singular,
            'description' => $this->description,
            'icon' => $this->icon,
            'color' => $this->color,
            'dataSource' => $this->data_source,
            'resource' => $this->resource,
            'fields' => $this->fieldDefinitions(),
            'actions' => array_merge((array) config('modules.default_actions', []), (array) ($this->actions ?? [])),
            'roles' => array_values((array) ($this->roles ?? [])),
            'categoryId' => $this->category_id,
            'menuOrder' => $this->menu_order,
            'pageSize' => $this->page_size,
            'isEnabled' => (bool) $this->is_enabled,
            'route' => config('modules.menu_route_prefix', '/index/m/').$this->slug,
            'endpoint' => '/modules/'.$this->slug.'/records',
            'createdAt' => optional($this->created_at)->toJSON(),
            'updatedAt' => optional($this->updated_at)->toJSON(),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function roleNamesOf($user): array
    {
        if ($user === null) {
            return [];
        }

        if (method_exists($user, 'getRoleNames')) {
            return $user->getRoleNames()->all();
        }

        return [];
    }
}
