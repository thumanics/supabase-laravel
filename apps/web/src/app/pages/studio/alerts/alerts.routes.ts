import { Routes } from '@angular/router';

/**
 * Studio › Alerts (`/index/studio/alerts`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const alertsRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./alerts.component').then((m) => m.AlertsComponent)
  }
];

export default alertsRoutes;
