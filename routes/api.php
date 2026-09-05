<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AppSettingsController;
use App\Http\Controllers\AssetAlertController;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\AssetMetricController;
use App\Http\Controllers\Auth\AuthenticateController;
use App\Http\Controllers\Auth\EmailVerifyController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CountryController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\FileUploadController;
use App\Http\Controllers\JobStatusController;
use App\Http\Controllers\ManageMenuController;
use App\Http\Controllers\MetricImportController;
use App\Http\Controllers\ModuleController;
use App\Http\Controllers\ModuleRecordController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\PortfolioController;
use App\Http\Controllers\PortfolioPerformanceController;
use App\Http\Controllers\PortfolioReportController;
use App\Http\Controllers\RolesController;
use App\Http\Controllers\UserCountryController;
use App\Http\Controllers\UserLanguageController;
use App\Http\Controllers\UserNotificationsController;
use App\Http\Controllers\UsersController;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Orion\Facades\Orion;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
|--------------------------------------------------------------------------
| Public routes
|--------------------------------------------------------------------------
| Everything here is reachable without a session. Each credential-bearing
| endpoint carries its own limiter (see AppServiceProvider::configureRateLimiting)
| on top of the global `api` limiter attached by throttleApi().
*/
Route::group(['middleware' => ['language', 'user.is.blocked']], function () {
    Route::post('login', [AuthenticateController::class, 'login'])
        ->middleware(['isadmin:user', 'throttle:login'])
        ->defaults('expected_role', 'user');
    Route::post('admin/login', [AuthenticateController::class, 'login'])
        ->middleware(['isadmin:admin', 'throttle:login'])
        ->defaults('expected_role', 'admin');
    Route::post('register', [RegisterController::class, 'store'])->middleware('throttle:register');

    Route::post('forgot-password', [ForgotPasswordController::class, 'index'])->middleware('throttle:password-reset');
    Route::post('/reset-password', [ForgotPasswordController::class, 'reset'])->middleware('throttle:password-reset')->name('password-reset');
    Route::post('/email/verification-resend', [AuthenticateController::class, 'resendVerificationEmail'])->middleware('throttle:password-reset');
    Route::get('/email/verify/{id}/{hash}/{uuid}', [EmailVerifyController::class, 'verify'])->name('email.verify');

    // Public branding (name, logo, description) consumed by the login screen.
    Route::get('settings', [AppSettingsController::class, 'index'])->name('settings.index');

    // Intentionally public: unauthenticated callers get 200 + {status: false} instead
    // of a 401, because the frontend guards branch on response.status rather than
    // catching HTTP errors (and 401s were cluttering the browser console).
    Route::get('/authenticate', [AuthenticateController::class, 'status']);
});

Broadcast::routes(['middleware' => ['auth:sanctum', 'user.is.blocked', 'otp.verified']]);

/*
|--------------------------------------------------------------------------
| Authenticated, before the OTP gate
|--------------------------------------------------------------------------
| The only things an account with a pending second factor may do.
*/
Route::group(['middleware' => ['auth:sanctum', 'user.is.blocked', 'language']], function () {
    Route::post('/send-otp', [OtpController::class, 'sendOtp'])->middleware('throttle:otp');
    Route::post('/verify-otp', [OtpController::class, 'verifyOtp'])->middleware('throttle:otp');
    Route::post('logout', [AuthenticateController::class, 'logout']);
});

/*
|--------------------------------------------------------------------------
| Authenticated, verified, OTP satisfied
|--------------------------------------------------------------------------
*/
Route::group(['middleware' => ['auth:sanctum', 'user.is.blocked', 'verified', 'otp.verified', 'language']], function () {

    // ---- Administration only -------------------------------------------------
    Route::group(['middleware' => 'role:admin'], function () {
        Route::get('/users/stats', [UsersController::class, 'stats']);
        Route::get('/users/user-stats', [UsersController::class, 'userStats']);
        Route::get('/users/representants', [UsersController::class, 'getRepresentants']);
        Route::get('/users/actifs', [UsersController::class, 'actifs']);
        Route::get('/users/trashed', [UsersController::class, 'trashed']);
        Route::get('/users/bloques', [UsersController::class, 'bloques']);
        Route::post('/users/{slug}/block', [UsersController::class, 'blockUser']);
        Route::post('/users/{slug}/unblock', [UsersController::class, 'unblockUser']);
        Route::post('/users/{slug}/toggle-block', [UsersController::class, 'toggleBlock']);

        Route::get('/roles/count', fn () => response()->json(['count' => Role::count()]));
        Route::get('/permissions/count', fn () => response()->json(['count' => Permission::count()]));

        Route::post('settings', [AppSettingsController::class, 'store'])->name('settings.store');

        Route::prefix('backup')->controller(BackupController::class)->group(function () {
            Route::post('/run', 'run')->middleware('throttle:5,1');
            Route::get('/status', 'getStatus');
        });
    });

    // ---- Resources (authorization enforced per policy) ------------------------
    Orion::resource('users', UsersController::class);
    Orion::hasManyResource('users', 'languages', UserLanguageController::class);
    Orion::belongsToResource('users', 'country', UserCountryController::class);
    Orion::resource('documents', DocumentController::class);
    Orion::resource('countries', CountryController::class);
    Orion::resource('roles', RolesController::class);
    Orion::resource('permissions', PermissionController::class);
    Orion::resource('categories', CategoryController::class);
    Orion::resource('menus', ManageMenuController::class)->middleware('invalidate.menu.cache');
    Route::get('/user-menus', [ManageMenuController::class, 'getMenusForCurrentUser'])->name('menus.user');

    // ---- Infrastructure assets (lot 1)
    // The aggregate endpoint is declared BEFORE the Orion resource: Orion's
    // `{portfolio}` routes are registered first otherwise and swallow the
    // trailing segment.
    Route::get('/portfolios/{portfolio:slug}/overview', [PortfolioController::class, 'overview'])
        ->name('portfolios.overview');
    Orion::resource('portfolios', PortfolioController::class)->withSoftDeletes();
    Orion::resource('assets', AssetController::class)->withSoftDeletes();
    // ---- end lot 1

    // ---- Asset measurements (lot 2)
    // Both custom endpoints are declared BEFORE the Orion resources: Orion
    // registers `{asset_metric}` / `{metric_import}` routes that would
    // otherwise swallow the trailing segments.
    Route::get('/assets/{asset}/metrics/series', [AssetMetricController::class, 'series'])
        ->name('assets.metrics.series');
    Route::post('/assets/{asset}/metrics/import', [MetricImportController::class, 'import'])
        ->middleware('throttle:uploads')
        ->name('assets.metrics.import');
    Orion::resource('asset-metrics', AssetMetricController::class);
    Orion::resource('metric-imports', MetricImportController::class);
    // ---- end lot 2

    // ---- Performance and alerts (lot 3)
    // The consolidated view a fund manager opens on, and the alerts raised
    // against the assets. Both custom endpoints and the performance endpoint
    // are declared BEFORE the Orion resource, for the same reason as lots 1 and
    // 2: Orion registers `{portfolio}` / `{asset_alert}` routes that would
    // otherwise swallow the trailing segments.
    //
    // Reads are open to any authenticated account (AssetAlertPolicy,
    // PortfolioPolicy); `acknowledge` and `resolve` are admin-only, enforced by
    // the policy rather than by a `role:admin` group, so an unauthenticated
    // caller still gets a 401 and a member a 403.
    Route::get('/portfolios/{portfolio:slug}/performance', PortfolioPerformanceController::class)
        ->name('portfolios.performance');
    Route::post('/asset-alerts/{alert}/acknowledge', [AssetAlertController::class, 'acknowledge'])
        ->where('alert', '[0-9]+')
        ->name('asset-alerts.acknowledge');
    Route::post('/asset-alerts/{alert}/resolve', [AssetAlertController::class, 'resolve'])
        ->where('alert', '[0-9]+')
        ->name('asset-alerts.resolve');
    // Read-only on purpose: AssetAlertPolicy refuses create/update/delete,
    // because the only writer of the table is AssetAlertEvaluator.
    Orion::resource('asset-alerts', AssetAlertController::class);
    // ---- end lot 3

    // ---- Investor reports (lot 4)
    // Both custom endpoints are declared BEFORE the Orion resource, for the same
    // reason as lot 2: Orion registers `{portfolio_report}` routes that would
    // otherwise swallow the `/download` segment.
    Route::post('/portfolios/{portfolio:slug}/reports', [PortfolioReportController::class, 'generate'])
        ->name('portfolios.reports.generate');
    Route::get('/portfolio-reports/{report}/download', [PortfolioReportController::class, 'download'])
        ->where('report', '[0-9]+')
        ->name('portfolio-reports.download');
    Orion::resource('portfolio-reports', PortfolioReportController::class)->withSoftDeletes();
    // ---- end lot 4

    // ---- Runtime, database-driven modules ------------------------------------
    // Definitions. Deliberately NOT inside the `role:admin` sub-group: reads are
    // open to every authenticated account (the composer UI and the runtime both
    // need them) while writes are admin-only, and ModulePolicy already draws
    // that line.
    Orion::resource('modules', ModuleController::class)->withSoftDeletes();

    // Manifest consumed by the Angular runtime to build its routes and menu.
    Route::get('/modules-manifest', [ModuleController::class, 'manifest'])->name('modules.manifest');

    // Records of a `managed` module. Paths and payloads are pinned by the
    // Angular GenericApiService — do not rename them.
    Route::prefix('modules/{module:slug}/records')
        ->controller(ModuleRecordController::class)
        ->group(function () {
            Route::get('/', 'index')->name('modules.records.index');
            Route::post('/search', 'search')->name('modules.records.search');
            Route::post('/', 'store')->name('modules.records.store');
            Route::get('/{record}', 'show')->where('record', '[0-9]+')->name('modules.records.show');
            Route::match(['put', 'patch'], '/{record}', 'update')->where('record', '[0-9]+')->name('modules.records.update');
            Route::delete('/{record}', 'destroy')->where('record', '[0-9]+')->name('modules.records.destroy');
        });

    // ---- Files ---------------------------------------------------------------
    Route::prefix('files')->controller(FileUploadController::class)->middleware('throttle:uploads')->group(function () {
        Route::post('/upload-chunk', 'uploadChunk');
        Route::post('/upload-complete', 'uploadComplete');
        Route::get('/user-files', 'getUserFiles');
        Route::delete('/{fileId}', 'deleteFile');
    });
    Route::post('documents/files/{media}', [DocumentController::class, 'updateFile'])->where('media', '[0-9]+');
    Route::get('documents/{document:slug}/{filename}', [DocumentController::class, 'serveFile'])
        ->middleware('localFix')
        ->name('documents.serve');

    // ---- Activity, notifications, OTP preferences, jobs ----------------------
    Route::get('/activity-logs', [ActivityLogController::class, 'index']);

    Route::get('/notifications', [UserNotificationsController::class, 'index']);
    Route::put('/read-notification', [UserNotificationsController::class, 'markAsRead']);
    Route::get('/read-notifications', [UserNotificationsController::class, 'listAllReadNotifications']);
    Route::post('/read-all-others-notifications', [UserNotificationsController::class, 'markReceivedNotificationsAsRead']);

    Route::post('/toggle-otp', [OtpController::class, 'toggleOtp']);

    Route::get('/user-jobs', [JobStatusController::class, 'indexForUser'])->name('user-jobs.index');
});
