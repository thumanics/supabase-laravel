import { Routes } from '@angular/router';

/**
 * Studio › Configuration (`/index/studio/configuration`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const configurationRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./configuration.component').then((m) => m.ConfigurationComponent)
  }
];

export default configurationRoutes;
