import { Routes } from '@angular/router';

/**
 * Studio › Reports (`/index/studio/reports`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const reportsRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./reports.component').then((m) => m.ReportsComponent)
  }
];

export default reportsRoutes;
