<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SupabaseLaravel\Webhooks\Http\Controllers\WebhookController;
use SupabaseLaravel\Webhooks\Http\Controllers\WebhookDeliveryController;
use SupabaseLaravel\Webhooks\WebhooksServiceProvider;

Route::group([
    'prefix' => (string) config('webhooks.routes.prefix', 'api/webhooks'),
    'middleware' => array_merge((array) config('webhooks.routes.middleware', ['api', 'auth:sanctum']), ['can:'.WebhooksServiceProvider::ABILITY]),
    'as' => 'webhooks.',
], function (): void {
    Route::get('/', [WebhookController::class, 'index'])->name('index');
    Route::post('/', [WebhookController::class, 'store'])->name('store');
    Route::get('tables', [WebhookController::class, 'tables'])->name('tables');
    // Each call sends an outgoing request: ten a minute per administrator.
    Route::post('{webhook}/test', [WebhookController::class, 'test'])->whereNumber('webhook')->middleware('throttle:10,1')->name('test');
    Route::get('{webhook}', [WebhookController::class, 'show'])->whereNumber('webhook')->name('show');
    Route::match(['put', 'patch'], '{webhook}', [WebhookController::class, 'update'])->whereNumber('webhook')->name('update');
    Route::delete('{webhook}', [WebhookController::class, 'destroy'])->whereNumber('webhook')->name('destroy');

    Route::get('{webhook}/deliveries', [WebhookDeliveryController::class, 'index'])->whereNumber('webhook')->name('deliveries.index');
    Route::get('{webhook}/deliveries/{delivery}', [WebhookDeliveryController::class, 'show'])->whereNumber(['webhook', 'delivery'])->name('deliveries.show');
    Route::post('{webhook}/deliveries/{delivery}/replay', [WebhookDeliveryController::class, 'replay'])->whereNumber(['webhook', 'delivery'])->name('deliveries.replay');
});
