<?php

use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\Route;
use SupabaseLaravel\Storage\Http\Controllers\AdminPolicyController;
use SupabaseLaravel\Storage\Http\Controllers\BucketController;
use SupabaseLaravel\Storage\Http\Controllers\ObjectController;
use SupabaseLaravel\Storage\Http\Controllers\ResumableUploadController;
use SupabaseLaravel\Storage\Http\Controllers\S3Controller;
use SupabaseLaravel\Storage\Http\Controllers\SignedUrlController;
use SupabaseLaravel\Storage\Http\Middleware\ThrottleS3Requests;

/*
| Supabase Storage API layout. Order matters: the fixed /object/<word>/
| routes are declared before the catch-all /object/{bucket}/{path}, and
| those words are reserved bucket ids (BucketRequest::RESERVED_IDS).
*/

$config = config('supabase-storage.routes');
$authMiddleware = (array) $config['auth_middleware'];

if ((bool) config('supabase-storage.rls.enabled')) {
    $authMiddleware = array_merge($authMiddleware, (array) config('supabase-storage.rls.middleware'));
}

Route::prefix((string) $config['prefix'])
    ->middleware((array) $config['middleware'])
    ->name('supabase-storage.')
    ->group(function () use ($authMiddleware): void {
        $path = '.+';

        // S3 protocol: no session, each request is signed with an S3 access
        // key (AWS Signature Version 4), checked by the controller. Its own
        // rate limit (per access key and address, answered in S3 XML) in
        // place of the `api` limiter of the group.
        if ((bool) config('supabase-storage.s3.enabled', true)) {
            Route::any('s3/{path?}', S3Controller::class)
                ->where('path', '.*')
                ->withoutMiddleware(['throttle:api', ThrottleRequests::class.':api', ThrottleRequestsWithRedis::class.':api'])
                ->middleware(ThrottleS3Requests::class)
                ->name('s3');
        }

        // Without authentication: public buckets and signed URLs.
        Route::get('object/public/{bucket}/{path}', [ObjectController::class, 'downloadPublic'])->where('path', $path)->name('object.public');
        Route::get('object/info/public/{bucket}/{path}', [ObjectController::class, 'infoPublic'])->where('path', $path)->name('object.info.public');
        Route::get('render/image/public/{bucket}/{path}', [ObjectController::class, 'renderPublic'])->where('path', $path)->name('render.public');
        Route::get('object/sign/{bucket}/{path}', [SignedUrlController::class, 'download'])->where('path', $path)->name('object.sign.download');
        Route::get('render/image/sign/{bucket}/{path}', [SignedUrlController::class, 'download'])->where('path', $path)->name('render.sign');
        Route::put('object/upload/sign/{bucket}/{path}', [SignedUrlController::class, 'upload'])->where('path', $path)->name('object.upload.sign.put');

        Route::middleware($authMiddleware)->group(function () use ($path): void {
            // Studio: read-only view of the RLS policies of the storage tables.
            Route::get('admin/policies', [AdminPolicyController::class, 'index'])->name('admin.policies');

            Route::get('bucket', [BucketController::class, 'index'])->name('bucket.index');
            Route::post('bucket', [BucketController::class, 'store'])->name('bucket.store');
            Route::get('bucket/{bucket}', [BucketController::class, 'show'])->name('bucket.show');
            Route::put('bucket/{bucket}', [BucketController::class, 'update'])->name('bucket.update');
            Route::post('bucket/{bucket}/empty', [BucketController::class, 'empty'])->name('bucket.empty');
            Route::delete('bucket/{bucket}', [BucketController::class, 'destroy'])->name('bucket.destroy');

            Route::post('object/list/{bucket}', [ObjectController::class, 'list'])->name('object.list');
            Route::post('object/move', [ObjectController::class, 'move'])->name('object.move');
            Route::post('object/copy', [ObjectController::class, 'copy'])->name('object.copy');

            Route::post('object/sign/{bucket}', [SignedUrlController::class, 'signMany'])->name('object.sign.many');
            Route::post('object/sign/{bucket}/{path}', [SignedUrlController::class, 'sign'])->where('path', $path)->name('object.sign');
            Route::post('object/upload/sign/{bucket}/{path}', [SignedUrlController::class, 'createUploadUrl'])->where('path', $path)->name('object.upload.sign');

            Route::get('object/info/authenticated/{bucket}/{path}', [ObjectController::class, 'info'])->where('path', $path)->name('object.info.authenticated');
            Route::get('object/info/{bucket}/{path}', [ObjectController::class, 'info'])->where('path', $path)->name('object.info');
            Route::get('object/authenticated/{bucket}/{path}', [ObjectController::class, 'download'])->where('path', $path)->name('object.authenticated');
            Route::get('render/image/authenticated/{bucket}/{path}', [ObjectController::class, 'render'])->where('path', $path)->name('render.authenticated');

            Route::post('object/{bucket}/{path}', [ObjectController::class, 'upload'])->where('path', $path)->name('object.upload');
            Route::put('object/{bucket}/{path}', [ObjectController::class, 'update'])->where('path', $path)->name('object.update');
            Route::get('object/{bucket}/{path}', [ObjectController::class, 'download'])->where('path', $path)->name('object.download');
            Route::delete('object/{bucket}/{path}', [ObjectController::class, 'destroy'])->where('path', $path)->name('object.destroy');
            Route::delete('object/{bucket}', [ObjectController::class, 'destroyMany'])->name('object.destroy.many');

            if ((bool) config('supabase-storage.resumable.enabled', true)) {
                Route::options('upload/resumable', [ResumableUploadController::class, 'options'])->name('resumable.options');
                Route::post('upload/resumable', [ResumableUploadController::class, 'create'])->name('resumable.create');
                Route::get('upload/resumable/{id}', [ResumableUploadController::class, 'show'])->name('resumable.show');
                Route::patch('upload/resumable/{id}', [ResumableUploadController::class, 'patch'])->name('resumable.patch');
                Route::delete('upload/resumable/{id}', [ResumableUploadController::class, 'destroy'])->name('resumable.destroy');
            }
        });
    });
