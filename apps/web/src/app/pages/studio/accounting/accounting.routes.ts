import { Routes } from '@angular/router';

/**
 * Studio › Comptabilité (`/index/studio/accounting`). The parent route in
 * `app.routes.ts` carries the admin guard and the `accounting` brick guard.
 */
export const accountingRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./accounting.component').then((m) => m.AccountingComponent)
  }
];

export default accountingRoutes;
