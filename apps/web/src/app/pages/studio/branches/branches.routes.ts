import { Routes } from '@angular/router';

/**
 * Studio › Branches (`/index/studio/branches`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const branchesRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./branches.component').then((m) => m.BranchesComponent)
  }
];

export default branchesRoutes;
