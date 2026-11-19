import { Routes } from '@angular/router';
import { featureGuard } from '../../../guards/feature.guard';

/**
 * Studio › operations (`/index/studio/ops`): auth settings, unified
 * journal, job history, scheduled tasks and webhooks. The parent route in
 * `app.routes.ts` carries the admin guard; every sub-zone is lazy.
 */
export const opsRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./ops-shell.component').then((m) => m.OpsShellComponent),
    children: [
      { path: '', pathMatch: 'full', redirectTo: 'auth-settings' },
      {
        path: 'auth-settings',
        loadComponent: () =>
          import('./auth-settings/auth-settings.component').then((m) => m.AuthSettingsComponent)
      },
      {
        // Identity providers of the single sign-on, next to the auth settings.
        path: 'sso-providers',
        loadComponent: () =>
          import('./sso-providers/sso-providers.component').then((m) => m.SsoProvidersComponent)
      },
      {
        // Read-only state of the WAL archiving (point in time) and of the replica.
        path: 'database',
        loadComponent: () =>
          import('./database/database-status.component').then((m) => m.DatabaseStatusComponent)
      },
      {
        path: 'logs',
        loadComponent: () => import('./logs/logs.component').then((m) => m.LogsComponent)
      },
      {
        path: 'jobs',
        loadComponent: () => import('./jobs/jobs.component').then((m) => m.JobsComponent)
      },
      {
        path: 'cron',
        canActivate: [featureGuard],
        data: { feature: 'cron' },
        loadComponent: () => import('./cron/cron.component').then((m) => m.CronComponent)
      },
      {
        path: 'webhooks',
        canActivate: [featureGuard],
        data: { feature: 'webhooks' },
        loadComponent: () => import('./webhooks/webhooks.component').then((m) => m.WebhooksComponent)
      }
    ]
  }
];

export default opsRoutes;
