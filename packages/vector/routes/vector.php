<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SupabaseLaravel\Vector\Http\Controllers\AdminVectorController;

/*
| Administration of the vector package (the Studio "Vectors" screen):
| administrators only, checked by the Form Requests.
*/
Route::group([
    'prefix' => (string) config('vector.routes.prefix', 'vector/v1'),
    'middleware' => (array) config('vector.routes.middleware', ['api', 'auth:sanctum']),
    'as' => 'vector.',
], function (): void {
    Route::get('admin/status', [AdminVectorController::class, 'status'])->name('admin.status');
    Route::post('admin/tables/{table}/reindex', [AdminVectorController::class, 'reindex'])
        ->where('table', '[A-Za-z_][A-Za-z0-9_]*')
        ->name('admin.tables.reindex');
});
