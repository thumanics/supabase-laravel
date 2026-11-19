import { Routes } from '@angular/router';

/**
 * Studio › Log drains (`/index/studio/log-drains`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const logDrainsRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./log-drains.component').then((m) => m.LogDrainsComponent)
  }
];

export default logDrainsRoutes;
