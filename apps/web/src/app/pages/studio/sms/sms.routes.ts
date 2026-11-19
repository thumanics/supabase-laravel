import { Routes } from '@angular/router';

/**
 * Studio › SMS (`/index/studio/sms`). The parent route in `app.routes.ts`
 * carries the admin guard.
 */
export const smsRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./sms.component').then((m) => m.SmsComponent)
  }
];

export default smsRoutes;
