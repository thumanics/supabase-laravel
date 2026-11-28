import { Routes } from '@angular/router';

/**
 * Studio › Database › Roles (`/index/studio/roles`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const rolesRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./roles.component').then((m) => m.RolesComponent)
  }
];

export default rolesRoutes;
