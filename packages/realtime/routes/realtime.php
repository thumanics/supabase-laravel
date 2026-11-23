<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SupabaseLaravel\Realtime\Http\Controllers\AdminOutboxController;
use SupabaseLaravel\Realtime\Http\Controllers\AdminPublicationController;
use SupabaseLaravel\Realtime\Http\Controllers\BroadcastController;
use SupabaseLaravel\Realtime\Http\Controllers\ReplayController;

Route::group([
    'prefix' => (string) config('realtime.routes.prefix', 'realtime/v1'),
    'middleware' => (array) config('realtime.routes.middleware', ['api', 'auth:sanctum']),
    'as' => 'realtime.',
], function (): void {
    Route::post('broadcast', BroadcastController::class)->name('broadcast');
    // Broadcast Replay: the messages of a private channel sent from the database.
    Route::get('replay', ReplayController::class)->middleware('throttle:120,1')->name('replay');

    // Studio: administrators only, checked by the Form Requests.
    Route::get('admin/publications', [AdminPublicationController::class, 'index'])->name('admin.publications.index');
    Route::post('admin/publications', [AdminPublicationController::class, 'store'])->name('admin.publications.store');
    Route::delete('admin/publications/{table}', [AdminPublicationController::class, 'destroy'])
        ->where('table', '[A-Za-z_][A-Za-z0-9_]*')
        ->name('admin.publications.destroy');
    Route::get('admin/outbox/stats', AdminOutboxController::class)->name('admin.outbox.stats');
});
