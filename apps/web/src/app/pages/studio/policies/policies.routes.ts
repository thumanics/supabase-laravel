import { Routes } from '@angular/router';

/**
 * Studio › Row policies (`/index/studio/policies`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const policiesRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./policies.component').then((m) => m.PoliciesComponent)
  }
];

export default policiesRoutes;
