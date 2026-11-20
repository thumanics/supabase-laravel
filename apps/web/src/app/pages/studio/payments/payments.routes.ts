import { Routes } from '@angular/router';

/**
 * Studio › Paiements (`/index/studio/payments`). The parent route in
 * `app.routes.ts` carries the admin guard and the `payments` brick guard.
 */
export const paymentsRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./payments.component').then((m) => m.PaymentsComponent)
  }
];

export default paymentsRoutes;
