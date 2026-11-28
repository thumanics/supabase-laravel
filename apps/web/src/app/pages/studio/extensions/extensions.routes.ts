import { Routes } from '@angular/router';

/**
 * Studio › Database › Extensions (`/index/studio/extensions`). The parent route in
 * `app.routes.ts` carries the admin guard.
 */
export const extensionsRoutes: Routes = [
  {
    path: '',
    loadComponent: () => import('./extensions.component').then((m) => m.ExtensionsComponent)
  }
];

export default extensionsRoutes;
