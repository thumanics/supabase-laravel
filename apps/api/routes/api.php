<?php

use App\Http\Controllers\AccessTokenController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Admin\BackupArchiveController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\JobHistoryController;
use App\Http\Controllers\AppSettingsController;
use App\Http\Controllers\Auth\AuthenticateController;
use App\Http\Controllers\Auth\EmailVerifyController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\Chat\ChannelController;
use App\Http\Controllers\Chat\MemberController;
use App\Http\Controllers\Chat\MessageActionController;
use App\Http\Controllers\Chat\MessageController;
use App\Http\Controllers\Chat\RealtimeTokenController;
use App\Http\Controllers\Cli\BranchesController as CliBranchesController;
use App\Http\Controllers\Cli\FunctionsController as CliFunctionsController;
use App\Http\Controllers\Cli\SchemaController as CliSchemaController;
use App\Http\Controllers\Cli\WhoamiController;
use App\Http\Controllers\CountryController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\FileUploadController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\JobStatusController;
use App\Http\Controllers\ManageMenuController;
use App\Http\Controllers\McpController;
use App\Http\Controllers\ModuleController;
use App\Http\Controllers\ModuleRecordController;
use App\Http\Controllers\OAuth\AuthorizationController;
use App\Http\Controllers\OAuth\AuthorizedApplicationController;
use App\Http\Controllers\Payments\PaymentController;
use App\Http\Controllers\Payments\PaymentWebhookController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\PhoenixAuthController;
use App\Http\Controllers\RolesController;
use App\Http\Controllers\Sms\GatewayWebhookController;
use App\Http\Controllers\Sms\TwilioWebhookController;
use App\Http\Controllers\Studio\AccountingEntriesController;
use App\Http\Controllers\Studio\AccountingExportsController;
use App\Http\Controllers\Studio\AccountingSetupController;
use App\Http\Controllers\Studio\AdvisorController;
use App\Http\Controllers\Studio\AiAssistantController;
use App\Http\Controllers\Studio\AlertChannelsController;
use App\Http\Controllers\Studio\AlertRulesController;
use App\Http\Controllers\Studio\AlertsController;
use App\Http\Controllers\Studio\AlertSilencesController;
use App\Http\Controllers\Studio\ApiDocsController;
use App\Http\Controllers\Studio\ApiKeysController;
use App\Http\Controllers\Studio\AuthHooksController;
use App\Http\Controllers\Studio\BranchesController;
use App\Http\Controllers\Studio\ConnectionsController;
use App\Http\Controllers\Studio\DashboardController as StudioDashboardController;
use App\Http\Controllers\Studio\DatabaseBackupController;
use App\Http\Controllers\Studio\DatabaseStatusController;
use App\Http\Controllers\Studio\EdgeFunctionsController;
use App\Http\Controllers\Studio\EmailTemplatesController;
use App\Http\Controllers\Studio\ExtensionsController;
use App\Http\Controllers\Studio\FunctionsController;
use App\Http\Controllers\Studio\ImpersonationController;
use App\Http\Controllers\Studio\LogDrainsController;
use App\Http\Controllers\Studio\MaintenanceController;
use App\Http\Controllers\Studio\MetricsController;
use App\Http\Controllers\Studio\OAuthClientsController;
use App\Http\Controllers\Studio\PaymentsController as StudioPaymentsController;
use App\Http\Controllers\Studio\PlatformFeaturesController;
use App\Http\Controllers\Studio\PlatformSettingsController;
use App\Http\Controllers\Studio\PolicyController;
use App\Http\Controllers\Studio\RealtimeKeyController;
use App\Http\Controllers\Studio\ReportsController;
use App\Http\Controllers\Studio\RolesController as StudioRolesController;
use App\Http\Controllers\Studio\SchemaController;
use App\Http\Controllers\Studio\SmsController;
use App\Http\Controllers\Studio\SqlController;
use App\Http\Controllers\Studio\StorageS3KeysController;
use App\Http\Controllers\Studio\ThirdPartyIssuersController;
use App\Http\Controllers\Studio\TriggersController;
use App\Http\Controllers\Studio\VaultController;
use App\Http\Controllers\UserCountryController;
use App\Http\Controllers\UserLanguageController;
use App\Http\Controllers\UserNotificationsController;
use App\Http\Controllers\UsersController;
use App\Http\Middleware\RequireAccessToken;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Orion\Facades\Orion;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

// MCP server (Model Context Protocol, Streamable HTTP): personal access tokens only,
// checked by McpController (scope `mcp` by EnforceAccessToken, then per tool).
Route::post('/mcp', [McpController::class, 'handle'])->name('mcp.handle');
Route::match(['GET', 'PUT', 'PATCH', 'DELETE'], '/mcp', [McpController::class, 'notAllowed'])->name('mcp.not-allowed');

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
        ->middleware(['isadmin:user', 'throttle:login', 'auth.captcha'])
        ->defaults('expected_role', 'user');
    Route::post('admin/login', [AuthenticateController::class, 'login'])
        ->middleware(['isadmin:admin', 'throttle:login', 'auth.captcha'])
        ->defaults('expected_role', 'admin');
    // `auth.signup`: refused (403 signup_disabled) when an administrator closed
    // the sign-ups (packages/auth settings).
    Route::post('register', [RegisterController::class, 'store'])->middleware(['auth.signup', 'throttle:register', 'auth.captcha']);

    Route::post('forgot-password', [ForgotPasswordController::class, 'index'])->middleware(['throttle:password-reset', 'auth.captcha']);
    Route::post('/reset-password', [ForgotPasswordController::class, 'reset'])->middleware('throttle:password-reset')->name('password-reset');
    Route::post('/email/verification-resend', [AuthenticateController::class, 'resendVerificationEmail'])->middleware(['throttle:password-reset', 'auth.captcha']);
    Route::get('/email/verify/{id}/{hash}/{uuid}', [EmailVerifyController::class, 'verify'])->name('email.verify');

    // Public branding (name, logo, description) consumed by the login screen.
    Route::get('settings', [AppSettingsController::class, 'index'])->name('settings.index');

    // Intentionally public: unauthenticated callers get 200 + {status: false} instead
    // of a 401, because the frontend guards branch on response.status rather than
    // catching HTTP errors (and 401s were cluttering the browser console).
    Route::get('/authenticate', [AuthenticateController::class, 'status']);
});

// Download of a backup archive: no session, only the temporary signed link
// an administrator obtained from POST /backup/archives/{name}/link. The link
// works once and for that administrator (BackupDownloadGrants).
Route::get('/backup/archives/{name}/download', [BackupArchiveController::class, 'download'])
    ->where('name', '[A-Za-z0-9][A-Za-z0-9._-]*')
    ->middleware(['signed', 'throttle:30,1'])
    ->name('backup.archives.download');

// Download of an accounting export (Studio > Comptabilité > Exports): no session,
// only the one-minute signed link an administrator obtained from
// POST /studio/accounting/exports/link, valid once, for that administrator.
Route::get('/accounting/exports/download', [AccountingExportsController::class, 'download'])
    ->middleware(['feature:accounting,machine', 'signed', 'throttle:30,1'])
    ->name('accounting.exports.download');

// Prometheus exposition: no session, a bearer token (config studio.reports.token)
// and a 404 while none is set. Never counted in the traffic report.
Route::get('/metrics', MetricsController::class)->middleware(['throttle:120,1', 'feature:metrics,machine'])->name('metrics');

// Delivery reports of the SMS providers (Studio > SMS): no session, the request is
// signed (HMAC of the gateway, X-Twilio-Signature) and the route is a 404 while no
// key is configured.
Route::post('/sms/webhooks/android-gateway', GatewayWebhookController::class)->middleware('throttle:120,1')->name('sms.webhooks.android-gateway');
// Mobile money providers call this one (Wave, Orange Money, MTN MoMo): verified
// inside, 404 while the payments brick is off.
Route::match(['post', 'put'], '/payments/webhooks/{provider}', PaymentWebhookController::class)
    ->middleware(['feature:payments,machine', 'throttle:120,1'])->name('payments.webhooks');
Route::post('/sms/webhooks/twilio', TwilioWebhookController::class)->middleware('throttle:120,1')->name('sms.webhooks.twilio');

// Uptime monitors: public, throttled, no secret; 200 (ok, degraded) or 503 (down).
// Never counted in the traffic report (studio.reports.ignored_routes: health*).
Route::get('/health', HealthController::class)->middleware('throttle:60,1')->name('health');

Broadcast::routes(['middleware' => ['feature:realtime', 'auth:sanctum', 'user.is.blocked', 'otp.verified']]);
// Pusher user authentication (/api/broadcasting/user-auth), same gates: binds
// the socket to the account so that blocking it can terminate its connections.
Broadcast::userRoutes(['middleware' => ['feature:realtime', 'auth:sanctum', 'user.is.blocked', 'otp.verified']]);
// The same question asked by a client of the Phoenix realtime server: a
// token listing the channels it may join (PhoenixBroadcaster::authorize).
Route::post('/broadcasting/phoenix', PhoenixAuthController::class)
    ->middleware(['feature:realtime', 'auth:sanctum', 'user.is.blocked', 'otp.verified', 'throttle:120,1'])
    ->name('broadcasting.phoenix');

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
    // Ends a "view as" session: reachable by the session that runs as the account (ApplyImpersonation).
    Route::delete('/studio/impersonation', [ImpersonationController::class, 'destroy'])->middleware('throttle:60,1')->name('studio.impersonation.destroy');
});

/*
|--------------------------------------------------------------------------
| Authenticated, verified, OTP satisfied
|--------------------------------------------------------------------------
*/
Route::group(['middleware' => ['auth:sanctum', 'user.is.blocked', 'verified', 'otp.verified', 'language']], function () {

    // ---- Administration only -------------------------------------------------
    Route::group(['middleware' => 'role:admin'], function () {
        Route::get('/users/{slug}/access-tokens', [AccessTokenController::class, 'userIndex'])->where('slug', '[A-Za-z0-9._-]+')->middleware('throttle:60,1')->name('users.access-tokens.index');
        Route::delete('/users/{slug}/access-tokens/{id}', [AccessTokenController::class, 'userDestroy'])->where('slug', '[A-Za-z0-9._-]+')->whereUuid('id')->middleware('throttle:30,1')->name('users.access-tokens.destroy');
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
        Route::put('settings/theme', [AppSettingsController::class, 'theme'])->name('settings.theme');

        Route::prefix('backup')->controller(BackupController::class)->group(function () {
            Route::post('/run', 'run')->middleware('throttle:5,1');
            Route::get('/status', 'getStatus');
        });

        // Archives of the backup disk (Studio > Backups): list and temporary
        // signed download link. Restoring stays `php artisan backup:restore`.
        Route::get('/backup/archives', [BackupArchiveController::class, 'index'])->name('backup.archives.index');
        Route::post('/backup/archives/{name}/link', [BackupArchiveController::class, 'link'])
            ->where('name', '[A-Za-z0-9][A-Za-z0-9._-]*')
            ->middleware('throttle:30,1')
            ->name('backup.archives.link');

        // Studio > Branches: copies of the database to try a schema change on.
        // Never with a token; creating, merging and deleting need a recent authentication.
        Route::get('/studio/branches', [BranchesController::class, 'index'])->middleware('throttle:60,1')->name('studio.branches.index');
        Route::get('/studio/branches/{name}/diff', [BranchesController::class, 'diff'])->where('name', '[a-z][a-z0-9_-]{1,39}')->middleware('throttle:30,1')->name('studio.branches.diff');
        Route::middleware(['auth.reauth', 'throttle:10,1'])->group(function () {
            Route::post('/studio/branches', [BranchesController::class, 'store'])->name('studio.branches.store');
            Route::post('/studio/branches/{name}/merge', [BranchesController::class, 'merge'])->where('name', '[a-z][a-z0-9_-]{1,39}')->name('studio.branches.merge');
            Route::delete('/studio/branches/{name}', [BranchesController::class, 'destroy'])->where('name', '[a-z][a-z0-9_-]{1,39}')->name('studio.branches.destroy');
        });

        // Studio > AI assistant: proposes a SQL query, a row policy or a module; runs nothing.
        Route::post('/studio/ai/generate', AiAssistantController::class)->middleware(['feature:ai_assistant', 'throttle:10,1'])->name('studio.ai.generate');

        // The SQL editor, the row policies and the schema designer work on a
        // database branch when the session of an administrator sends `X-Branch`
        // (UseStudioBranch): nothing else ever reads a branch.
        Route::middleware('studio.branch')->group(function () {
            // Studio > SQL: one statement, read only unless config studio.sql.allow_writes.
            Route::post('/studio/sql', SqlController::class)->middleware('throttle:60,1')->name('studio.sql');

            // Studio > Row policies: read always; writes need config studio.policies.allow_writes.
            Route::get('/studio/policies', [PolicyController::class, 'index'])->name('studio.policies.index');
            Route::post('/studio/policies', [PolicyController::class, 'store'])->middleware('throttle:60,1')->name('studio.policies.store');
            Route::put('/studio/policies/{table}/rls', [PolicyController::class, 'rls'])->middleware('throttle:60,1')->name('studio.policies.rls');
            Route::delete('/studio/policies/{table}/{policy}', [PolicyController::class, 'destroy'])->middleware('throttle:60,1')->name('studio.policies.destroy');

            // Studio > Tables > Schema: read always; a change needs config studio.schema.allow_writes
            // and a recent authentication, and is never reachable with a token.
            Route::get('/studio/schema', [SchemaController::class, 'index'])->middleware('throttle:60,1')->name('studio.schema.index');
            Route::prefix('studio/schema/tables')->name('studio.schema.')->middleware(['auth.reauth', 'throttle:30,1'])->group(function () {
                Route::post('/', [SchemaController::class, 'storeTable'])->name('tables.store');
                Route::post('/{table}/columns', [SchemaController::class, 'storeColumn'])->name('columns.store');
                Route::patch('/{table}/columns/{column}', [SchemaController::class, 'renameColumn'])->name('columns.rename');
                Route::delete('/{table}/columns/{column}', [SchemaController::class, 'destroyColumn'])->name('columns.destroy');
                Route::post('/{table}/foreign-keys', [SchemaController::class, 'storeForeignKey'])->name('foreign-keys.store');
                Route::delete('/{table}/foreign-keys/{constraint}', [SchemaController::class, 'destroyForeignKey'])->name('foreign-keys.destroy');
            });

            // Studio > Database > Extensions, Functions, Triggers: read always; each write needs its
            // own switch (config studio.database_objects.*.allow_writes) and a recent authentication.
            Route::get('/studio/extensions', [ExtensionsController::class, 'index'])->middleware('throttle:60,1')->name('studio.extensions.index');
            Route::get('/studio/functions', [FunctionsController::class, 'index'])->middleware('throttle:60,1')->name('studio.functions.index');
            Route::get('/studio/functions/{id}', [FunctionsController::class, 'show'])->whereNumber('id')->middleware('throttle:60,1')->name('studio.functions.show');
            Route::get('/studio/triggers', [TriggersController::class, 'index'])->middleware('throttle:60,1')->name('studio.triggers.index');
            Route::middleware(['auth.reauth', 'throttle:30,1'])->group(function () {
                Route::post('/studio/extensions', [ExtensionsController::class, 'store'])->name('studio.extensions.store');
                Route::delete('/studio/extensions/{name}', [ExtensionsController::class, 'destroy'])->where('name', '[A-Za-z0-9_.-]{1,63}')->name('studio.extensions.destroy');
                Route::post('/studio/functions', [FunctionsController::class, 'store'])->name('studio.functions.store');
                Route::delete('/studio/functions/{id}', [FunctionsController::class, 'destroy'])->whereNumber('id')->name('studio.functions.destroy');
                Route::post('/studio/triggers', [TriggersController::class, 'store'])->name('studio.triggers.store');
                Route::put('/studio/triggers/{id}/enabled', [TriggersController::class, 'enabled'])->whereNumber('id')->name('studio.triggers.enabled');
                Route::delete('/studio/triggers/{id}', [TriggersController::class, 'destroy'])->whereNumber('id')->name('studio.triggers.destroy');
            });
        });

        // Studio > Edge Functions (not Studio > Functions, the SQL ones): read always; the
        // deployments, settings, deletions and test calls need a recent authentication.
        $edgeFunction = '[A-Za-z0-9][A-Za-z0-9_-]{0,62}';
        Route::get('/studio/edge-functions', [EdgeFunctionsController::class, 'index'])->middleware('throttle:60,1')->name('studio.edge-functions.index');
        Route::get('/studio/edge-functions/{slug}', [EdgeFunctionsController::class, 'show'])->where('slug', $edgeFunction)->middleware('throttle:60,1')->name('studio.edge-functions.show');
        Route::middleware(['auth.reauth', 'throttle:30,1'])->group(function () use ($edgeFunction) {
            Route::post('/studio/edge-functions', [EdgeFunctionsController::class, 'store'])->name('studio.edge-functions.store');
            Route::patch('/studio/edge-functions/{slug}', [EdgeFunctionsController::class, 'update'])->where('slug', $edgeFunction)->name('studio.edge-functions.update');
            Route::delete('/studio/edge-functions/{slug}', [EdgeFunctionsController::class, 'destroy'])->where('slug', $edgeFunction)->name('studio.edge-functions.destroy');
            Route::post('/studio/edge-functions/{slug}/invoke', [EdgeFunctionsController::class, 'invoke'])->where('slug', $edgeFunction)->name('studio.edge-functions.invoke');
        });

        // Studio > Database > Roles: the roles belong to the cluster, a branch is not involved.
        Route::get('/studio/roles', [StudioRolesController::class, 'index'])->middleware('throttle:60,1')->name('studio.roles.index');
        Route::middleware(['auth.reauth', 'throttle:30,1'])->group(function () {
            Route::post('/studio/roles', [StudioRolesController::class, 'store'])->name('studio.roles.store');
            Route::patch('/studio/roles/{role}', [StudioRolesController::class, 'update'])->where('role', '[^/]{1,63}')->name('studio.roles.update');
            Route::delete('/studio/roles/{role}', [StudioRolesController::class, 'destroy'])->where('role', '[^/]{1,63}')->name('studio.roles.destroy');
        });

        // Studio > Database: WAL archiving (point in time), replica and backups.
        Route::get('/studio/database/status', DatabaseStatusController::class)->name('studio.database.status');
        Route::get('/studio/database/remotes', [DatabaseBackupController::class, 'remotes'])->name('studio.database.remotes.index');
        // Writes: rows the backup companion of the database stack picks up.
        // Each needs a recent authentication (auth.reauth, packages/auth).
        Route::middleware(['auth.reauth', 'throttle:60,1'])->group(function () {
            Route::post('/studio/database/remotes', [DatabaseBackupController::class, 'storeRemote'])->name('studio.database.remotes.store');
            Route::put('/studio/database/remotes/{remote}', [DatabaseBackupController::class, 'updateRemote'])->whereNumber('remote')->name('studio.database.remotes.update');
            Route::delete('/studio/database/remotes/{remote}', [DatabaseBackupController::class, 'destroyRemote'])->whereNumber('remote')->name('studio.database.remotes.destroy');
            Route::post('/studio/database/restore', [DatabaseBackupController::class, 'restore'])->name('studio.database.restore');
        });

        // Studio > Connections: the sessions of the database. Cancelling a
        // query or terminating a connection needs a recent authentication.
        Route::get('/studio/connections', [ConnectionsController::class, 'index'])->name('studio.connections.index');
        Route::middleware(['auth.reauth', 'throttle:60,1'])->group(function () {
            Route::post('/studio/connections/{pid}/cancel', [ConnectionsController::class, 'cancel'])->where('pid', '[0-9]{1,10}')->name('studio.connections.cancel');
            Route::post('/studio/connections/{pid}/terminate', [ConnectionsController::class, 'terminate'])->where('pid', '[0-9]{1,10}')->name('studio.connections.terminate');
        });

        // Studio > Advisor: findings from the catalogs; dismissals hide a finding per object.
        Route::get('/studio/advisor', [AdvisorController::class, 'index'])->middleware('throttle:30,1')->name('studio.advisor.index');
        Route::post('/studio/advisor/dismissals', [AdvisorController::class, 'dismiss'])->middleware('throttle:60,1')->name('studio.advisor.dismiss');
        Route::delete('/studio/advisor/dismissals', [AdvisorController::class, 'restore'])->middleware('throttle:60,1')->name('studio.advisor.restore');

        // Studio > Reports: API traffic, database, jobs and realtime health.
        Route::get('/studio/reports', [ReportsController::class, 'show'])->middleware(['feature:metrics', 'throttle:30,1'])->name('studio.reports.show');

        // Studio > Log drains: export of the logs, activity and audit trail to
        // HTTP, Loki, Sentry or S3. Writes and the test need a recent authentication.
        Route::get('/studio/log-drains', [LogDrainsController::class, 'index'])->middleware('feature:log_drains')->name('studio.log-drains.index');
        Route::middleware(['feature:log_drains', 'auth.reauth', 'throttle:60,1'])->group(function () {
            Route::post('/studio/log-drains', [LogDrainsController::class, 'store'])->name('studio.log-drains.store');
            Route::put('/studio/log-drains/{drain}', [LogDrainsController::class, 'update'])->whereNumber('drain')->name('studio.log-drains.update');
            Route::delete('/studio/log-drains/{drain}', [LogDrainsController::class, 'destroy'])->whereNumber('drain')->name('studio.log-drains.destroy');
            Route::post('/studio/log-drains/{drain}/test', [LogDrainsController::class, 'test'])->whereNumber('drain')->name('studio.log-drains.test');
        });

        // Studio > Alerts: rules, channels, history and silences. The writes and
        // the channel test need a recent authentication.
        Route::get('/studio/alerts', [AlertsController::class, 'index'])->middleware('feature:alerts')->name('studio.alerts.index');
        Route::get('/studio/alerts/metrics', [AlertsController::class, 'metrics'])->middleware(['feature:alerts', 'throttle:30,1'])->name('studio.alerts.metrics');
        Route::get('/studio/alerts/events', [AlertsController::class, 'events'])->middleware(['feature:alerts', 'throttle:60,1'])->name('studio.alerts.events');
        Route::middleware(['feature:alerts', 'auth.reauth', 'throttle:60,1'])->group(function () {
            Route::post('/studio/alerts/rules', [AlertRulesController::class, 'store'])->name('studio.alerts.rules.store');
            Route::put('/studio/alerts/rules/{rule}', [AlertRulesController::class, 'update'])->whereNumber('rule')->name('studio.alerts.rules.update');
            Route::delete('/studio/alerts/rules/{rule}', [AlertRulesController::class, 'destroy'])->whereNumber('rule')->name('studio.alerts.rules.destroy');
            Route::post('/studio/alerts/channels', [AlertChannelsController::class, 'store'])->name('studio.alerts.channels.store');
            Route::put('/studio/alerts/channels/{channel}', [AlertChannelsController::class, 'update'])->whereNumber('channel')->name('studio.alerts.channels.update');
            Route::delete('/studio/alerts/channels/{channel}', [AlertChannelsController::class, 'destroy'])->whereNumber('channel')->name('studio.alerts.channels.destroy');
            Route::post('/studio/alerts/channels/{channel}/test', [AlertChannelsController::class, 'test'])->whereNumber('channel')->name('studio.alerts.channels.test');
            Route::post('/studio/alerts/silences', [AlertSilencesController::class, 'store'])->name('studio.alerts.silences.store');
            Route::delete('/studio/alerts/silences/{silence}', [AlertSilencesController::class, 'destroy'])->whereNumber('silence')->name('studio.alerts.silences.destroy');
        });

        // Studio > SMS: provider status, log, test message and webhook registration
        // (the last two need a recent authentication).
        Route::get('/studio/sms', [SmsController::class, 'index'])->middleware('throttle:30,1')->name('studio.sms.index');
        Route::get('/studio/sms/messages', [SmsController::class, 'messages'])->middleware('throttle:60,1')->name('studio.sms.messages');
        Route::post('/studio/sms/test', [SmsController::class, 'test'])->middleware(['auth.reauth', 'throttle:5,1'])->name('studio.sms.test');
        Route::post('/studio/sms/webhook/register', [SmsController::class, 'registerWebhook'])->middleware(['auth.reauth', 'throttle:10,1'])->name('studio.sms.webhook');

        // Studio > Modèles d'e-mails: the templates per language, preview with sample
        // data, test send; the writes and the test need a recent authentication.
        Route::prefix('studio/email-templates')->name('studio.email-templates.')->group(function () {
            $key = '[a-z_]+\.[a-z_]+';
            $locale = 'fr|en|pt';

            Route::get('/', [EmailTemplatesController::class, 'index'])->middleware('throttle:60,1')->name('index');
            Route::put('/layout', [EmailTemplatesController::class, 'layout'])->middleware(['auth.reauth', 'throttle:30,1'])->name('layout');
            Route::get('/{key}/{locale}', [EmailTemplatesController::class, 'show'])->where(['key' => $key, 'locale' => $locale])->middleware('throttle:120,1')->name('show');
            Route::put('/{key}/{locale}', [EmailTemplatesController::class, 'update'])->where(['key' => $key, 'locale' => $locale])->middleware(['auth.reauth', 'throttle:30,1'])->name('update');
            Route::delete('/{key}/{locale}', [EmailTemplatesController::class, 'destroy'])->where(['key' => $key, 'locale' => $locale])->middleware(['auth.reauth', 'throttle:30,1'])->name('destroy');
            Route::post('/{key}/{locale}/preview', [EmailTemplatesController::class, 'preview'])->where(['key' => $key, 'locale' => $locale])->middleware('throttle:120,1')->name('preview');
            Route::post('/{key}/{locale}/test', [EmailTemplatesController::class, 'test'])->where(['key' => $key, 'locale' => $locale])->middleware(['auth.reauth', 'throttle:5,1'])->name('test');
        });

        // Studio > Coffre de secrets: never a value, except the reveal (recent
        // authentication, logged, throttled). Every write needs a recent authentication.
        Route::prefix('studio/vault')->name('studio.vault.')->group(function () {
            $name = '[A-Za-z0-9][A-Za-z0-9._:-]{1,158}';

            Route::get('/', [VaultController::class, 'index'])->middleware('throttle:60,1')->name('index');
            Route::post('/', [VaultController::class, 'store'])->middleware(['auth.reauth', 'throttle:30,1'])->name('store');
            Route::get('/{name}/log', [VaultController::class, 'accessLog'])->where('name', $name)->middleware('throttle:60,1')->name('log');
            Route::put('/{name}', [VaultController::class, 'update'])->where('name', $name)->middleware(['auth.reauth', 'throttle:30,1'])->name('update');
            Route::post('/{name}/reveal', [VaultController::class, 'reveal'])->where('name', $name)->middleware(['auth.reauth', 'throttle:10,1'])->name('reveal');
            Route::post('/{name}/rotate', [VaultController::class, 'rotate'])->where('name', $name)->middleware(['auth.reauth', 'throttle:30,1'])->name('rotate');
            Route::post('/{name}/rollback', [VaultController::class, 'rollback'])->where('name', $name)->middleware(['auth.reauth', 'throttle:30,1'])->name('rollback');
            Route::delete('/{name}', [VaultController::class, 'destroy'])->where('name', $name)->middleware(['auth.reauth', 'throttle:30,1'])->name('destroy');
        });

        // Studio > Hooks d'authentification: the hook points, their implementation
        // (PostgreSQL function or signed webhook) and the test call. Every write
        // and the test need a recent authentication. Never reachable with a token.
        Route::prefix('studio/auth-hooks')->name('studio.auth-hooks.')->group(function () {
            $hook = '[a-z_]{1,40}';

            Route::get('/', [AuthHooksController::class, 'index'])->middleware('throttle:60,1')->name('index');
            Route::put('/{hook}', [AuthHooksController::class, 'update'])->where('hook', $hook)->middleware(['auth.reauth', 'throttle:30,1'])->name('update');
            Route::post('/{hook}/secret', [AuthHooksController::class, 'rotateSecret'])->where('hook', $hook)->middleware(['auth.reauth', 'throttle:30,1'])->name('secret');
            Route::post('/{hook}/test', [AuthHooksController::class, 'test'])->where('hook', $hook)->middleware(['auth.reauth', 'throttle:30,1'])->name('test');
        });

        // Studio > Stockage > Accès S3: the access keys of the S3 compatible
        // endpoint (/storage/v1/s3). The secret is shown once, at creation;
        // creating and revoking need a recent authentication. Never reachable
        // with a token.
        Route::prefix('studio/storage/s3-keys')->name('studio.storage.s3-keys.')->middleware('feature:storage')->group(function () {
            Route::get('/', [StorageS3KeysController::class, 'index'])->middleware('throttle:60,1')->name('index');
            Route::post('/', [StorageS3KeysController::class, 'store'])->middleware(['auth.reauth', 'throttle:30,1'])->name('store');
            Route::delete('/{id}', [StorageS3KeysController::class, 'destroy'])->whereNumber('id')->middleware(['auth.reauth', 'throttle:30,1'])->name('destroy');
        });

        // Studio > API docs: the tables and functions of /rest/v1 with their columns (read only).
        Route::get('/studio/api-docs', [ApiDocsController::class, 'index'])->middleware('throttle:30,1')->name('studio.api-docs.index');

        // Studio > API keys: the keys of the project (publishable / secret). The key is
        // shown once, at creation; creating and revoking need a recent authentication.
        // Never reachable with a token.
        Route::prefix('studio/api-keys')->name('studio.api-keys.')->group(function () {
            Route::get('/', [ApiKeysController::class, 'index'])->middleware('throttle:60,1')->name('index');
            Route::post('/', [ApiKeysController::class, 'store'])->middleware(['auth.reauth', 'throttle:30,1'])->name('store');
            Route::delete('/{id}', [ApiKeysController::class, 'destroy'])->whereNumber('id')->middleware(['auth.reauth', 'throttle:30,1'])->name('destroy');
        });

        // Studio > API keys: the anon key of the realtime (Phoenix) tenant, for a stock
        // supabase-js client (public, like a publishable key).
        Route::get('/studio/realtime-key', RealtimeKeyController::class)->middleware('throttle:60,1')->name('studio.realtime-key');

        // Studio > Fournisseurs d'identité > Jetons tiers: the token issuers the Data
        // API and the storage trust. Every write needs a recent authentication.
        // Never reachable with a token. (The OpenID Connect providers of the other
        // tab are /auth/v1/admin/sso/providers, packages/auth.)
        Route::prefix('studio/identity-providers/issuers')->name('studio.identity-providers.issuers.')->group(function () {
            Route::get('/', [ThirdPartyIssuersController::class, 'index'])->middleware('throttle:60,1')->name('index');
            Route::post('/', [ThirdPartyIssuersController::class, 'store'])->middleware(['auth.reauth', 'throttle:30,1'])->name('store');
            Route::put('/{id}', [ThirdPartyIssuersController::class, 'update'])->whereUuid('id')->middleware(['auth.reauth', 'throttle:30,1'])->name('update');
            Route::delete('/{id}', [ThirdPartyIssuersController::class, 'destroy'])->whereUuid('id')->middleware(['auth.reauth', 'throttle:30,1'])->name('destroy');
        });

        // Studio > Applications OAuth: clients (a confidential client's secret is shown once).
        // Never reachable with a token (AccessTokenScopes::neverWithToken).
        Route::prefix('studio/oauth/clients')->name('studio.oauth.clients.')->group(function () {
            Route::get('/', [OAuthClientsController::class, 'index'])->middleware('throttle:60,1')->name('index');
            Route::post('/', [OAuthClientsController::class, 'store'])->middleware(['auth.reauth', 'throttle:30,1'])->name('store');
            Route::delete('/{id}', [OAuthClientsController::class, 'destroy'])->whereUuid('id')->middleware(['auth.reauth', 'throttle:30,1'])->name('destroy');
        });

        // Studio > Comptabilité (SYSCOHADA): entries, chart, journals, rules, periods
        // and export links. Validating, reversing and closing need a recent authentication.
        Route::prefix('studio/accounting')->name('studio.accounting.')->middleware(['feature:accounting', 'throttle:120,1'])->group(function () {
            Route::get('/meta', [AccountingSetupController::class, 'meta'])->name('meta');
            Route::get('/entries', [AccountingEntriesController::class, 'index'])->name('entries.index');
            Route::post('/entries', [AccountingEntriesController::class, 'store'])->name('entries.store');
            Route::get('/entries/{entry}', [AccountingEntriesController::class, 'show'])->whereNumber('entry')->name('entries.show');
            Route::delete('/entries/{entry}', [AccountingEntriesController::class, 'destroy'])->whereNumber('entry')->name('entries.destroy');
            Route::post('/entries/{entry}/validate', [AccountingEntriesController::class, 'validateEntry'])->whereNumber('entry')->middleware('auth.reauth')->name('entries.validate');
            Route::post('/entries/{entry}/reverse', [AccountingEntriesController::class, 'reverse'])->whereNumber('entry')->middleware('auth.reauth')->name('entries.reverse');

            Route::get('/accounts', [AccountingSetupController::class, 'accounts'])->name('accounts.index');
            Route::post('/accounts', [AccountingSetupController::class, 'storeAccount'])->name('accounts.store');
            Route::put('/accounts/{account}', [AccountingSetupController::class, 'updateAccount'])->whereNumber('account')->name('accounts.update');
            Route::get('/journals', [AccountingSetupController::class, 'journals'])->name('journals.index');
            Route::post('/journals', [AccountingSetupController::class, 'storeJournal'])->name('journals.store');
            Route::put('/journals/{journal}', [AccountingSetupController::class, 'updateJournal'])->whereNumber('journal')->name('journals.update');

            Route::get('/rules', [AccountingSetupController::class, 'rules'])->name('rules.index');
            Route::put('/settings', [AccountingSetupController::class, 'updateSettings'])->name('settings.update');
            Route::post('/rules/modules', [AccountingSetupController::class, 'storeModuleRule'])->name('rules.modules.store');
            Route::put('/rules/modules/{rule}', [AccountingSetupController::class, 'updateModuleRule'])->whereNumber('rule')->name('rules.modules.update');
            Route::delete('/rules/modules/{rule}', [AccountingSetupController::class, 'destroyModuleRule'])->whereNumber('rule')->name('rules.modules.destroy');
            Route::post('/rules/modules/{rule}/preview', [AccountingSetupController::class, 'previewModuleRule'])->whereNumber('rule')->name('rules.modules.preview');
            Route::post('/rules/modules/{rule}/generate', [AccountingSetupController::class, 'generateModuleRule'])->whereNumber('rule')->name('rules.modules.generate');

            Route::get('/periods', [AccountingSetupController::class, 'periods'])->name('periods.index');
            Route::post('/periods/{period}/close', [AccountingSetupController::class, 'closePeriod'])->whereNumber('period')->middleware('auth.reauth')->name('periods.close');

            Route::post('/exports/link', [AccountingExportsController::class, 'link'])->name('exports.link');
        });

        // Studio > Paiements: providers, payments, refresh, refund and test payment
        // (refund and test need a recent authentication).
        Route::middleware('feature:payments')->group(function () {
            Route::get('/studio/payments', [StudioPaymentsController::class, 'index'])->middleware('throttle:30,1')->name('studio.payments.index');
            Route::get('/studio/payments/items', [StudioPaymentsController::class, 'items'])->middleware('throttle:60,1')->name('studio.payments.items');
            Route::post('/studio/payments/test', [StudioPaymentsController::class, 'test'])->middleware(['auth.reauth', 'throttle:5,1'])->name('studio.payments.test');
            Route::get('/studio/payments/{payment}', [StudioPaymentsController::class, 'show'])->whereUuid('payment')->name('studio.payments.show');
            Route::post('/studio/payments/{payment}/refresh', [StudioPaymentsController::class, 'refresh'])->whereUuid('payment')->middleware('throttle:30,1')->name('studio.payments.refresh');
            Route::post('/studio/payments/{payment}/refund', [StudioPaymentsController::class, 'refund'])->whereUuid('payment')->middleware(['auth.reauth', 'throttle:10,1'])->name('studio.payments.refund');
        });

        // Studio > Configuration: platform settings changed from the UI instead
        // of the .env (platform_settings). Writes need a recent authentication.
        Route::get('/studio/platform-settings', [PlatformSettingsController::class, 'index'])->name('studio.platform-settings.index');
        Route::middleware(['auth.reauth', 'throttle:30,1'])->group(function () {
            Route::put('/studio/platform-settings', [PlatformSettingsController::class, 'update'])->name('studio.platform-settings.update');
            Route::post('/studio/platform-settings/metrics-token', [PlatformSettingsController::class, 'rotateMetricsToken'])->name('studio.platform-settings.metrics-token');
        });

        // Studio > Voir en tant que: an administrator views the application as an account.
        Route::post('/studio/impersonation', [ImpersonationController::class, 'store'])->middleware(['auth.reauth', 'throttle:10,1'])->name('studio.impersonation.store');
        Route::get('/studio/impersonation', [ImpersonationController::class, 'index'])->middleware('throttle:60,1')->name('studio.impersonation.index');

        // Studio > Modules de la plateforme: the bricks an administrator turns on
        // or off (PlatformFeatures). Writes need a recent authentication.
        Route::get('/studio/features', [PlatformFeaturesController::class, 'index'])->name('studio.features.index');
        Route::put('/studio/features/{feature}', [PlatformFeaturesController::class, 'update'])
            ->middleware(['auth.reauth', 'throttle:30,1'])->name('studio.features.update');
        // What a role reaches and sees (read only; same code path as /user-menus).
        Route::get('/studio/features/preview', [PlatformFeaturesController::class, 'preview'])->name('studio.features.preview');

        // Maintenance mode (EnforceMaintenance, in the `api` group): the state is
        // read freely, a write needs a recent authentication.
        Route::get('/studio/maintenance', [MaintenanceController::class, 'show'])->name('studio.maintenance.show');
        Route::put('/studio/maintenance', [MaintenanceController::class, 'update'])
            ->middleware(['auth.reauth', 'throttle:30,1'])->name('studio.maintenance.update');

        // Dashboard: key figures, sign-ins per day, state of the services.
        Route::get('/admin/dashboard', DashboardController::class)->name('admin.dashboard');
        Route::get('/studio/dashboard', StudioDashboardController::class)->middleware('throttle:60,1')->name('studio.dashboard');

        // Job history (job_statuses, every queued job): administrators only.
        Route::get('/admin/jobs', [JobHistoryController::class, 'index'])->name('admin.jobs.index');
        Route::get('/admin/jobs/{job}', [JobHistoryController::class, 'show'])->whereNumber('job')->name('admin.jobs.show');
        Route::post('/admin/jobs/{job}/retry', [JobHistoryController::class, 'retry'])->whereNumber('job')->name('admin.jobs.retry');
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

    // ---- Mobile money payments (brick `payments`) ---------------------------
    // The reads run under `rls` (row policy: the owner only); the writes are the server's.
    // OAuth 2.1 authorization server, the part that needs the user's session (never a token,
    // see AccessTokenScopes::neverWithToken): the consent page's context, the decision, and the
    // applications the user authorised. The protocol endpoints are in routes/oauth.php.
    Route::prefix('oauth')->name('oauth.')->group(function () {
        Route::get('/authorization', [AuthorizationController::class, 'context'])->middleware('throttle:60,1')->name('context');
        Route::post('/authorize/decision', [AuthorizationController::class, 'decision'])->middleware('throttle:30,1')->name('decision');
        Route::get('/applications', [AuthorizedApplicationController::class, 'index'])->middleware('throttle:60,1')->name('applications.index');
        Route::delete('/applications/{client}', [AuthorizedApplicationController::class, 'destroy'])->whereUuid('client')->middleware('throttle:30,1')->name('applications.destroy');
    });

    // Scoped personal access tokens (`sl_pat_…`): an account's own tokens, managed
    // with a session or an ordinary access token, never with a personal access token.
    Route::prefix('access-tokens')->name('access-tokens.')->group(function () {
        Route::get('/', [AccessTokenController::class, 'index'])->middleware('throttle:60,1')->name('index');
        Route::get('/scopes', [AccessTokenController::class, 'scopes'])->middleware('throttle:60,1')->name('scopes');
        Route::post('/', [AccessTokenController::class, 'store'])->middleware(['auth.reauth', 'throttle:30,1'])->name('store');
        Route::delete('/{id}', [AccessTokenController::class, 'destroy'])->whereUuid('id')->middleware('throttle:30,1')->name('destroy');
    });

    Route::prefix('payments')->name('payments.')->middleware('feature:payments')->group(function () {
        Route::get('/', [PaymentController::class, 'index'])->middleware(['rls', 'throttle:60,1'])->name('index');
        Route::post('/', [PaymentController::class, 'store'])->middleware('throttle:payments-create')->name('store');
        Route::get('/{payment}', [PaymentController::class, 'show'])->whereUuid('payment')->middleware(['rls', 'throttle:120,1'])->name('show');
        Route::post('/{payment}/refresh', [PaymentController::class, 'refresh'])->whereUuid('payment')->middleware('throttle:12,1')->name('refresh');
    });

    Route::get('/user-jobs', [JobStatusController::class, 'indexForUser'])->name('user-jobs.index');
});

/*
|--------------------------------------------------------------------------
| Chat (PROGRAMME.md, phase 10)
|--------------------------------------------------------------------------
| Same gates as the data API (verified account, second factor satisfied),
| then `rls`: every query runs under the caller's database role and the row
| policies of the chat tables decide (migration create_chat_tables). The ids
| are plain strings resolved inside that context (App\Services\Chat\ChatAccess),
| not route model bindings, which would be read as the connection role.
*/
Route::prefix('chat')
    ->name('chat.')
    ->middleware(['feature:chat', 'auth:sanctum', 'user.is.blocked', 'verified', 'otp.verified', 'language', 'rls'])
    ->group(function () {
        Route::get('users', [ChannelController::class, 'users'])->name('users');
        Route::get('realtime', RealtimeTokenController::class)->name('realtime');
        Route::post('direct', [ChannelController::class, 'direct'])->name('direct');

        Route::get('channels', [ChannelController::class, 'index'])->name('channels.index');
        Route::get('channels/directory', [ChannelController::class, 'directory'])->name('channels.directory');
        Route::post('channels', [ChannelController::class, 'store'])->name('channels.store');

        Route::prefix('channels/{channel}')->whereUuid('channel')->group(function () {
            Route::get('/', [ChannelController::class, 'show'])->name('channels.show');
            Route::patch('/', [ChannelController::class, 'update'])->name('channels.update');
            Route::delete('/', [ChannelController::class, 'destroy'])->name('channels.destroy');

            Route::post('join', [MemberController::class, 'join'])->name('channels.join');
            Route::post('leave', [MemberController::class, 'leave'])->name('channels.leave');
            Route::get('members', [MemberController::class, 'index'])->name('members.index');
            Route::post('members', [MemberController::class, 'store'])->name('members.store');
            Route::patch('members/{user}', [MemberController::class, 'update'])->whereNumber('user')->name('members.update');
            Route::delete('members/{user}', [MemberController::class, 'destroy'])->whereNumber('user')->name('members.destroy');

            Route::get('messages', [MessageController::class, 'index'])->name('messages.index');
            Route::post('messages', [MessageController::class, 'store'])->middleware('throttle:chat-messages')->name('messages.store');
            Route::post('read', [MessageController::class, 'read'])->name('channels.read');
            Route::get('pins', [MessageActionController::class, 'pins'])->name('channels.pins');
        });

        Route::get('search', [MessageActionController::class, 'search'])->middleware('throttle:60,1')->name('search');
        Route::prefix('messages/{message}')->whereUuid('message')->group(function () {
            Route::post('reactions', [MessageActionController::class, 'react'])->middleware('throttle:120,1')->name('messages.react');
            Route::post('pin', [MessageActionController::class, 'pin'])->name('messages.pin');
            Route::delete('pin', [MessageActionController::class, 'unpin'])->name('messages.unpin');
        });

        Route::patch('messages/{message}', [MessageController::class, 'update'])->whereUuid('message')
            ->middleware('throttle:chat-messages')->name('messages.update');
        Route::delete('messages/{message}', [MessageController::class, 'destroy'])->whereUuid('message')->name('messages.destroy');
    });

/*
|--------------------------------------------------------------------------
| CLI (`supabase-laravel`, packages/cli)
|--------------------------------------------------------------------------
| Personal access tokens only (RequireAccessToken), each route under a scope
| of its own (AccessTokenScopes: schema:read, schema:write, branches), which
| only an administrator holds. The SQL files of a diff run in a disposable
| database only, but a push applies to the main database the definitions
| computed from them, function bodies, policies and grants included: it is
| the SQL of whoever holds the token (SCHEMA_PUSH, off by default, then
| DECLARATIVE_ALLOW_CODE_PUSH and DECLARATIVE_ALLOW_SECURITY_PUSH).
*/
Route::prefix('cli/v1')->middleware(['auth:sanctum', 'user.is.blocked', 'verified', 'otp.verified', 'language', RequireAccessToken::class])->group(function () {
    Route::get('whoami', WhoamiController::class)->middleware('throttle:60,1')->name('cli.whoami');

    Route::middleware('role:admin')->group(function () {
        Route::get('schema/dump', [CliSchemaController::class, 'dump'])->middleware('throttle:30,1')->name('cli.schema.dump');
        Route::get('schema/types', [CliSchemaController::class, 'types'])->middleware('throttle:30,1')->name('cli.schema.types');
        Route::post('schema/diff', [CliSchemaController::class, 'diff'])->middleware('throttle:10,1')->name('cli.schema.diff');
        Route::post('schema/push', [CliSchemaController::class, 'push'])->middleware('throttle:5,1')->name('cli.schema.push');

        Route::get('branches', [CliBranchesController::class, 'index'])->middleware('throttle:60,1')->name('cli.branches.index');
        Route::get('branches/{name}/diff', [CliBranchesController::class, 'diff'])->where('name', '[a-z][a-z0-9_-]{1,39}')->middleware('throttle:30,1')->name('cli.branches.diff');
        Route::middleware('throttle:10,1')->group(function () {
            Route::post('branches', [CliBranchesController::class, 'store'])->name('cli.branches.store');
            Route::post('branches/{name}/merge', [CliBranchesController::class, 'merge'])->where('name', '[a-z][a-z0-9_-]{1,39}')->name('cli.branches.merge');
            Route::delete('branches/{name}', [CliBranchesController::class, 'destroy'])->where('name', '[a-z][a-z0-9_-]{1,39}')->name('cli.branches.destroy');
        });

        // Edge functions (scope `functions`): a deployment is code that runs on the next call.
        Route::get('functions', [CliFunctionsController::class, 'index'])->middleware('throttle:60,1')->name('cli.functions.index');
        Route::middleware('throttle:30,1')->group(function () {
            Route::post('functions', [CliFunctionsController::class, 'store'])->name('cli.functions.store');
            Route::delete('functions/{slug}', [CliFunctionsController::class, 'destroy'])->where('slug', '[A-Za-z0-9][A-Za-z0-9_-]{0,62}')->name('cli.functions.destroy');
        });
    });
});
