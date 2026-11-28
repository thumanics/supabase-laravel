import { moduleGuard } from 'src/app/guards/module-enabled.guard';
import { MODULE_ROUTE_PREFIX } from './core/modules/module.model';
import { modulesResolver } from './core/modules/modules.resolver';
import { authGuard } from './guards/auth.guard';
import { consoleHostGuard } from './pages/console/console.guard';
import { otpGuard } from './guards/otp.guard';
import { menuGuard } from './guards/menu.guard';
import { featureGuard } from './guards/feature.guard';
import { LayoutComponent } from './layouts/layout/layout.component';
import { VexRoutes } from '@vex/interfaces/vex-route.interface';
import { permissionGuard } from './guards/permission.guard';
import { Authority } from 'src/static-data/authority.constants';
import { settingsResolver } from './services/SettingsResolver';
import { documentRoutes } from './pages/document/document.routes';
import { menusResolver } from './pages/dashboard/menus.resolver';
import { usersResolver } from './pages/users/users.resolver';

export const appRoutes: VexRoutes = [
  {
    path: 'admin',
    loadChildren: () => import('./auth/auth-routes')
  },
  {
    path: '',
    canActivate: [],
    loadChildren: () => import('./auth/auth-routes')
  },
  {
    path: 'otp',
    canActivate: [otpGuard],
    loadComponent: () =>
      import('./auth/otp/otp.component').then((m) => m.OtpComponent)
  },
  {
    // Second factor of the login with an authenticator app (TOTP): same
    // gate as the e-mailed code, the session must be waiting for it.
    path: 'mfa',
    canActivate: [otpGuard],
    loadComponent: () =>
      import('./auth/mfa/mfa-challenge/mfa-challenge.component').then(
        (m) => m.MfaChallengeComponent
      )
  },
  {
    path: 'access-denied',
    canActivate: [],
    loadComponent: () =>
      import('./pages/access-denied/access-denied.component').then(
        (m) => m.AccessDeniedComponent
      )
  },
  {
    // What a person refused by the maintenance of the platform sees (public:
    // a visitor is refused too, only the administrators keep using the API).
    path: 'maintenance',
    loadComponent: () =>
      import('./pages/maintenance/maintenance.component').then(
        (m) => m.MaintenanceComponent
      )
  },
  {
    path: 'user-blocked',
    canActivate: [],
    loadComponent: () =>
      import('./pages/user-blocked/user-blocked.component').then(
        (m) => m.UserBlockedComponent
      )
  },

  {
    // Consent screen of the OAuth server: outside the shell, for a signed-in
    // account (the guard sends a visitor to sign in and back here).
    path: 'oauth/consent',
    canActivate: [authGuard],
    loadComponent: () =>
      import('./pages/oauth/consent/oauth-consent.component').then(
        (m) => m.OAuthConsentComponent
      )
  },
  {
    // Console of the platform administrators: served on the console host
    // only (the guard sends any other host back to the application), outside
    // the shell, and never linked from a menu.
    path: 'console',
    canActivate: [consoleHostGuard],
    loadChildren: () => import('./pages/console/console.routes')
  },
  {
    path: 'index',
    component: LayoutComponent,

    canActivate: [authGuard],
    canActivateChild: [menuGuard],
    resolve: {
      settingsData: settingsResolver,
      menusData: menusResolver,
      modulesData: modulesResolver
    },

    children: [
      {
        path: '',
        redirectTo: '',
        pathMatch: 'full'
      },
      {
        path: '',
        canActivate: [permissionGuard],
        data: {
          permissions: [Authority.ADMIN, Authority.USER] // Example required permissions
        },
        loadComponent: () =>
          import('./pages/dashboard/dashboard.component').then(
            (m) => m.DashboardComponent
          )
      },
      {
        path: 'dashboard',
        canActivate: [permissionGuard],
        data: {
          permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' }
        },
        loadComponent: () =>
          import(
            './pages/dashboard/dashboard-analytics/dashboard-analytics.component'
          ).then((m) => m.DashboardAnalyticsComponent)
      },

      {
        path: 'users',
        canActivate: [permissionGuard],
        data: {
          permissions: [Authority.ADMIN] // Example required permissions
        },
        loadComponent: () =>
          import('./pages/users/users.component').then((m) => m.UsersComponent),
        resolve: {
          usersData: usersResolver
        }
      },
      { path: 'studio/users', loadChildren: () => import('./pages/studio/users/users.routes').then((m) => m.studioUsersRoutes) },
      {
        path: 'document',
        canActivate: [permissionGuard],
        data: {
          permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' }
        },
        children: documentRoutes
      },
      {
        path: 'media-grid/:slug',
        loadComponent: () =>
          import('./pages/document/document-show/document-show.component').then(
            (m) => m.DocumentShowComponent
          )
      },
      { path: 'studio/tables', loadChildren: () => import('./pages/studio/tables/studio-tables.routes') },
      {
        path: 'jobs',
        canActivate: [permissionGuard],
        data: {
          permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' }
        },
        loadComponent: () =>
          import('./pages/job-status/job-status.component').then(
            (m) => m.JobStatusComponent
          )
      },
      {
        path: 'log',
        canActivate: [permissionGuard],
        data: {
          permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' }
        },
        loadComponent: () =>
          import('./pages/activity-logs/activity-logs.component').then(
            (m) => m.ActivityLogsComponent
          )
      },
      {
        path: 'show_notification', // Ou un chemin plus descriptif comme 'notification-details'
        loadComponent: () =>
          import(
            './pages/notifications/show-notification/show-notification.component'
          ).then((m) => m.ShowNotificationComponent)
      },
      {
        path: 'notauthorized',
        loadComponent: () =>
          import('./auth/errors/error-404/error-404.component').then(
            (m) => m.Error404Component
          )
      },
      {
        // Every signed-in account reads its own notifications (the API routes
        // are open to any authenticated user): no administrator gate here.
        path: 'notifications',
        loadChildren: () =>
          import('./pages/manage-notifications/notifications.routes')
      },
      {
        // Chat (phase 10): every signed-in account talks; the API decides,
        // row by row, which channels and messages it may read.
        path: 'chat',
        canActivate: [featureGuard],
        data: { feature: 'chat' },
        loadChildren: () => import('./pages/chat/chat.routes')
      },
      {
        path: 'role',
        canActivate: [permissionGuard],
        data: {
          permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' }
        },
        loadComponent: () =>
          import('./pages/roles/roles.component').then((m) => m.RolesComponent)
      },
      {
        path: 'permission',
        canActivate: [permissionGuard],
        data: {
          permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' }
        },
        loadComponent: () =>
          import('./pages/permissions/permissions.component').then(
            (m) => m.PermissionsComponent
          )
      },
      {
        // Open to every authenticated user: the `menus` row lists it for the
        // roles user AND admin, and ShowSettingsComponent filters its cards by
        // role itself. The admin-only child (`modules`) carries its own guard.
        path: 'settings',
        loadChildren: () => import('./pages/settings/settings-routes')
      },
      { path: 'studio/storage', canActivate: [permissionGuard, featureGuard], data: { feature: 'storage', permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/storage/storage.routes') },
      {
        path: 'managemenu',
        canActivate: [permissionGuard],
        data: {
          permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' }
        },
        loadChildren: () =>
          import('./pages/managemenu/managemenu.routes').then(
            (m) => m.managemenuRoutes
          )
      },
      {
        path: 'category',
        canActivate: [permissionGuard],
        data: {
          permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' }
        },
        loadChildren: () =>
          import('./pages/category-menu/category.route').then(
            (m) => m.categorymenuRoutes
          )
      },
      // Studio screens of the bricks that had no interface: admin only, lazy.
      { path: 'studio/realtime', canActivate: [permissionGuard, featureGuard], data: { feature: 'realtime', permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/realtime/realtime.routes') },
      { path: 'studio/vector', canActivate: [permissionGuard, featureGuard], data: { feature: 'vector', permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/vector/vector.routes') },
      { path: 'studio/policies', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/policies/policies.routes') },
      { path: 'studio/roles', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/roles/roles.routes') },
      { path: 'studio/extensions', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/extensions/extensions.routes') },
      { path: 'studio/functions', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/functions/functions.routes') },
      { path: 'studio/functions-edge', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/functions-edge/functions-edge.routes') },
      { path: 'studio/triggers', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/triggers/triggers.routes') },
      { path: 'studio/branches', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/branches/branches.routes') },
      { path: 'studio/connections', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/connections/connections.routes') },
      { path: 'studio/advisor', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/advisor/advisor.routes') },
      { path: 'studio/reports', canActivate: [permissionGuard, featureGuard], data: { feature: 'metrics', permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/reports/reports.routes') },
      { path: 'studio/configuration', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/configuration/configuration.routes') },
      { path: 'studio/log-drains', canActivate: [permissionGuard, featureGuard], data: { feature: 'log_drains', permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/log-drains/log-drains.routes') },
      { path: 'studio/alerts', canActivate: [permissionGuard, featureGuard], data: { feature: 'alerts', permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/alerts/alerts.routes') },
      { path: 'studio/payments', canActivate: [permissionGuard, featureGuard], data: { feature: 'payments', permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/payments/payments.routes') },
      { path: 'studio/accounting', canActivate: [permissionGuard, featureGuard], data: { feature: 'accounting', permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/accounting/accounting.routes') },
      { path: 'studio/vault', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/vault/vault.routes') },
      { path: 'studio/api-docs', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/api-docs/api-docs.routes') },
      { path: 'studio/api-keys', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/api-keys/api-keys.routes') },
      { path: 'studio/oauth', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/oauth/oauth-clients.routes') },
      { path: 'studio/auth-hooks', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/auth-hooks/auth-hooks.routes') },
      { path: 'studio/identity-providers', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/identity-providers/identity-providers.routes') },
      { path: 'studio/email-templates', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/email-templates/email-templates.routes') },
      { path: 'studio/sms', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/sms/sms.routes') },
      { path: 'studio/features', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/features/features.routes') },
      { path: 'studio/sql', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/sql/sql.routes') },
      { path: 'studio/backups', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/backups/backups.routes') },
      // The backup card used to be reached as `backup`: it now lives in the studio.
      { path: 'backup', pathMatch: 'full', redirectTo: 'studio/backups' },
      { path: 'studio/ops', canActivate: [permissionGuard], data: { permissions: { only: [Authority.ADMIN], redirectTo: '/access-denied' } }, loadChildren: () => import('./pages/studio/ops/ops.routes') },
      {
        // Runtime, database-driven modules. ONE route for every module: the
        // definition is fetched at runtime, nothing is generated at build time.
        path: `${MODULE_ROUTE_PREFIX}/:slug`,
        canActivate: [moduleGuard],
        loadComponent: () =>
          import('./core/modules/module-page.component').then(
            (m) => m.ModulePageComponent
          )
      },
      {
        path: 'not-found',
        loadComponent: () =>
          import('./auth/errors/error-404/error-404.component').then(
            (m) => m.Error404Component
          )
      },
      {
        path: '**',
        redirectTo: 'not-found'
      }
    ]
  },
  {
    path: '**',
    loadComponent: () =>
      import('./auth/errors/error-404/error-404.component').then(
        (m) => m.Error404Component
      )
  }
];
