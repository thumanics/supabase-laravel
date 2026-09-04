<?php

/*
|--------------------------------------------------------------------------
| Runtime, database-driven modules
|--------------------------------------------------------------------------
|
| Single source of truth for everything the module composer is allowed to
| produce. The Angular runtime renders whatever the API hands it, so every
| value that could widen the attack surface (field types, data sources,
| reserved column names) is pinned here rather than inferred from input.
|
| This replaces the old "dynamic route" generator, which wrote PHP files to
| disk from request input (security audit, VULN-022).
*/

return [

    /*
     | Field types a module definition may declare. Anything else is rejected
     | by App\Services\Modules\ModuleSchemaValidator.
     */
    'field_types' => [
        'text',
        'textarea',
        'number',
        'boolean',
        'date',
        'datetime',
        'select',
        'multiselect',
        'email',
        'url',
        'phone',
        'richtext',
        'file',
    ],

    /*
     | Types that REQUIRE a non-empty `options` list. Every other type must not
     | carry one.
     */
    'option_types' => [
        'select',
        'multiselect',
    ],

    /*
     | Keys a module field may never use: they collide with the columns of
     | `module_records` (or with the record envelope the API returns).
     */
    'reserved_field_keys' => [
        'id',
        'created_at',
        'updated_at',
        'deleted_at',
        'module_id',
        'created_by',
    ],

    /*
     | Accepted values for `modules.data_source`.
     */
    'data_sources' => [
        'managed',
        'resource',
    ],

    /*
     | Allow-list for `modules.resource` (data_source = 'resource'). A module
     | pointed at anything outside this list is rejected at validation time.
     */
    'resources' => [
        'users',
        'roles',
        'permissions',
        'categories',
        'countries',
        'documents',
        'menus',
    ],

    /*
     | Slugs a module may never claim.
     |
     | The first block is owned by the shared Angular table
     | (dynamic-data-table.component.html), which special-cases these values to
     | pick an action menu: a module slug colliding with one of them renders the
     | wrong menu and breaks the screen.
     |
     | The second block would collide with an existing /api path (or with the
     | manifest route itself), so `/api/modules/{slug}/records` and the front
     | route `/index/m/{slug}` would shadow a core endpoint.
     */
    'reserved_slugs' => [
        // Owned by the shared Angular table.
        'users',
        'roles',
        'permissions',
        'menus',
        'categories',
        'documents',
        'compte-inscriptions',
        'user-jobs',
        'stores',

        // Collide with an existing API path.
        'modules',
        'modules-manifest',
        'settings',
        'login',
        'logout',
        'register',
        'authenticate',
        'notifications',
        'activity-logs',
        'backup',
        'files',
        'user-menus',
        'send-otp',
        'verify-otp',
        'toggle-otp',
        'forgot-password',
        'reset-password',
        'countries',
    ],

    /*
     | The action toggles a module definition carries, with the defaults applied
     | when the administrator omits them.
     */
    'default_actions' => [
        'create' => true,
        'edit' => true,
        'delete' => true,
        'deleteAll' => false,
        'show' => true,
        'search' => true,
        'export' => false,
    ],

    /*
     | Route prefix used for the menu entry of a managed module.
     */
    'menu_route_prefix' => '/index/m/',

    /*
     | Pagination bounds for the record endpoints.
     */
    'default_page_size' => 10,
    'max_page_size' => 100,

    /*
     | Hard caps on a definition, so a single module cannot be used to build an
     | unbounded payload.
     */
    'max_fields' => 100,
    'max_options_per_field' => 200,
];
