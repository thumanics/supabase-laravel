import { Routes } from '@angular/router';

/**
 * Studio › Advisor (`/index/studio/advisor`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const advisorRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./advisor.component').then((m) => m.AdvisorComponent)
  }
];

export default advisorRoutes;
