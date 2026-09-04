<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AppSettingsController;
use App\Http\Controllers\Auth\AuthenticateController;
use App\Http\Controllers\Auth\EmailVerifyController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CountryController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\EmailTempDetailController;
use App\Http\Controllers\FileUploadController;
use App\Http\Controllers\JobStatusController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\ManageMenuController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\RolesController;
use App\Http\Controllers\UserCountryController;
use App\Http\Controllers\UserLanguageController;
use App\Http\Controllers\UserNotificationsController;
use App\Http\Controllers\UsersController;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Orion\Facades\Orion;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

// Routes pour l'admin (non soumises au mode maintenance)
Route::post('admin/login', [AuthenticateController::class, 'login'])->middleware('isadmin:admin');


Route::group(['middleware' => ['language', 'user.is.blocked']], function () {
    Route::post('forgot-password', [ForgotPasswordController::class, 'index']);
    Route::post('/reset-password', [ForgotPasswordController::class, 'reset'])->name(('password-reset'));
    Route::post('/email/verification-resend', [AuthenticateController::class, 'resendVerificationEmail']);
    Route::get('/email/verify/{id}/{hash}/{uuid}', [EmailVerifyController::class, 'verify'])->name('email.verify');

    Route::post('register', [RegisterController::class, 'store']);
    Route::post('login', [AuthenticateController::class, 'login'])->middleware('isadmin:user');
    Route::resource('settings', AppSettingsController::class)->only(['index', 'store']);
    // Intentionally public: unauthenticated callers get 200 + {status: false} instead
    // of a 401, because the frontend guards branch on response.status rather than
    // catching HTTP errors (and 401s were cluttering the browser console).
    Route::get('/authenticate', [AuthenticateController::class, 'status']);
    Route::get('/users/stats', [UsersController::class, 'stats']);
    Route::get('/users/user-stats', [UsersController::class, 'userStats']);
    Route::get('/users/representants', [UsersController::class, 'getRepresentants']);
    Route::get('/users/actifs', [UsersController::class, 'actifs']);
    Route::get('/users/trashed', [UsersController::class, 'trashed']);
    Route::get('/users/bloques', [UsersController::class, 'bloques']);

});

Broadcast::routes(['middleware' => 'auth:sanctum', 'user.is.blocked']);

Route::group(['middleware' => ['user.is.blocked', 'auth:sanctum', 'verified', 'language']], function () {

    Route::get('/roles/count', fn () => response()->json(['count' => Role::count()]));
    Route::get('/permissions/count', fn () => response()->json(['count' => Permission::count()]));

    // User blocking routes
    Route::post('/users/{slug}/block', [UsersController::class, 'blockUser']);
    Route::post('/users/{slug}/unblock', [UsersController::class, 'unblockUser']);
    Route::post('/users/{slug}/toggle-block', [UsersController::class, 'toggleBlock']);


    // File Upload Routes (Chunked & Complete)
    Route::prefix('files')->controller(FileUploadController::class)->group(function () {
        Route::post('/upload-chunk', 'uploadChunk');
        Route::post('/upload-complete', 'uploadComplete');
        Route::get('/user-files', 'getUserFiles');
        Route::delete('/{fileId}', 'deleteFile');
    });

    // Resources
    Orion::resource('users', UsersController::class);
    Orion::resource('documents', DocumentController::class);
    Orion::resource('documents', DocumentController::class)->middleware([HandleCors::class]);
    Orion::hasManyResource('users', 'languages', UserLanguageController::class);
    Orion::belongsToResource('users', 'country', UserCountryController::class);
    // Orion::resource('countries', CountryController::class);
    Orion::resource('roles', RolesController::class);
    Orion::resource('permissions', PermissionController::class);
    Orion::resource('categories', CategoryController::class);
    Orion::resource('menus', ManageMenuController::class)->middleware('invalidate.menu.cache');
    Route::get('/user-menus', [ManageMenuController::class, 'getMenusForCurrentUser'])->name('menus.user');


    // Activity Logs
    Route::get('/activity-logs', [ActivityLogController::class, 'index']);

    // Notifications
    Route::get('/sendmessage', [UserNotificationsController::class, 'triggerNewNotification']);
    Route::get('/notifications', [UserNotificationsController::class, 'index']);
    Route::put('/read-notification', [UserNotificationsController::class, 'markAsRead']);
    Route::get('/read-notifications', [UserNotificationsController::class, 'listAllReadNotifications']);
    Route::get('/read-all-others-notifications', [UserNotificationsController::class, 'markReceivedNotificationsAsRead']);

    // OTP
    Route::post('/send-otp', [OtpController::class, 'sendOtp']);
    Route::post('/toggle-otp', [OtpController::class, 'toggleOtp']);
    Route::post('/verify-otp', [OtpController::class, 'verifyOtp']);

    // Auth Status & Logout
    Route::get('logout', [AuthenticateController::class, 'logout']);
    // Backup
    Route::prefix('backup')->controller(BackupController::class)->group(function () {
        Route::post('/run', 'run');
        Route::get('/progress', 'getProgress');
        Route::get('/debug', 'debug');
    });

    // Documents
    Route::post('documents/files/{media}', [DocumentController::class, 'updateFile'])->where('media', '[0-9]+');


    Route::get('/user-jobs', [JobStatusController::class, 'indexForUser'])->name('user-jobs.index');
});
Orion::resource('countries', CountryController::class);

Route::group(['middleware' => ['auth:sanctum', 'localFix']], function () {
    Route::get('documents/{document:slug}/{filename}', [DocumentController::class, 'serveFile'])->name('documents.serve');

});
