<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SupabaseLaravel\Realtime\Http\Controllers\BroadcastController;

Route::group([
    'prefix' => (string) config('realtime.routes.prefix', 'realtime/v1'),
    'middleware' => (array) config('realtime.routes.middleware', ['api', 'auth:sanctum']),
    'as' => 'realtime.',
], function (): void {
    Route::post('broadcast', BroadcastController::class)->name('broadcast');
});
